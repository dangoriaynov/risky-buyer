#!/usr/bin/env bash
# Усе життя контейнера risky-buyer: ct deploy|update|backup|restore|check. Інтерфейс: uscc-backup/docs/ct.md.
. /usr/local/lib/ct/lib.sh

ROOT=/opt/risky-buyer
APP=$ROOT/server
DB=/var/lib/riskybuyer/riskybuyer.db

deps() {    # середовище лежить поруч із кодом, а не в .venv, тож pip_sync не підходить
    [[ -z "${CT_OFFLINE:-}" ]] || return 0
    [[ -x "$ROOT/venv/bin/python" ]] || as_owner "$ROOT" python3 -m venv venv
    log "pip: $APP"
    as_owner "$APP" "$ROOT/venv/bin/python" -m pip install --no-cache-dir -q -r requirements.txt -c constraints.txt
}

ct_deploy() {
    apt_install python3 python3-venv ca-certificates
    ensure_user risky-buyer "$ROOT"
    ensure_dir risky-buyer:risky-buyer 750 "$ROOT"
    ensure_dir risky-buyer:risky-buyer 755 "$APP"
    ensure_dir risky-buyer:risky-buyer 750 "${DB%/*}"
    ensure_dir root:risky-buyer 750 /etc/risky-buyer
    # Відбудова кладе маніфести раніше за скрипт, і батьківська тека там належить root.
    if no_code; then
        chown risky-buyer:risky-buyer "$ROOT"
        deps
    fi
}

ct_update() {
    deps
    restart risky-buyer.service
}

ct_backup() {
    files --exclude=venv --exclude=__pycache__ --exclude="$ROOT/.cache" "$ROOT" /etc/risky-buyer "${DB%/*}"
    dump_sqlite "${DB%/*}/*.db"
    need "$APP/app/main.py" "$DB" /etc/risky-buyer/risky-buyer.env
}

ct_restore() {
    restore_all
}

ct_check() {
    unit_ok risky-buyer.service
    http_ok http://127.0.0.1:8080/healthz '"ok"'
    rc_count_sqlite risky-buyer:entries_active $DB "select count(*) from entries where status='active'"
    rc_count_sqlite risky-buyer:entries_total $DB 'select count(*) from entries'
    rc_count_sqlite risky-buyer:api_keys $DB 'select count(*) from api_keys'
    rc_count_sqlite risky-buyer:api_keys_write $DB "select count(*) from api_keys where scope='write'"
    rc_count_sqlite risky-buyer:appeals $DB 'select count(*) from appeals'
}

rb_newkey() {    # rb_newkey <домен> → ключ у stdout; у базі лишається лише хеш
    (cd $APP && RB_DB="$DB" runuser -u risky-buyer -- $ROOT/venv/bin/python -m app.manage create-key "$1" write) | sed -n 2p
}

ct_ops() {
    local port base k1 k2 uid ph n
    rc_wait_port 8080 >/dev/null
    port=$(ss -ltnHp | awk -v p="pid=$(systemctl show -p MainPID --value risky-buyer)," 'index($0,p){n=split($4,a,":"); print a[n]; exit}')
    [[ -n "$port" ]] || { rc_fail "risky-buyer: сервіс слухає порт" "порт не знайдено"; return; }
    base=http://127.0.0.1:$port

    rc_http GET "$base/healthz"; rc_expect "risky-buyer: healthz" 200 '"ok"'
    for ph in "" terms privacy; do
        rc_http GET "$base/$ph"; rc_expect "risky-buyer: сторінка /$ph" 200 '<html|<!DOCTYPE'
    done

    rc_http GET "$base/v1/entries"; rc_expect "risky-buyer: список без ключа закритий" 401
    rc_http POST "$base/v1/entries" --json '{"entries":[{"phone":"0501234567","name":"rc-verify"}]}'
    rc_expect "risky-buyer: запис без ключа відхиляється" 401
    rc_http POST "$base/v1/entries" --header 'Authorization: Bearer rc-verify-bad' --json '{"entries":[{"phone":"0501234567"}]}'
    rc_expect "risky-buyer: запис з хибним ключем відхиляється" 403

    k1=$(rb_newkey rc-verify-owner.test); k2=$(rb_newkey rc-verify-other.test)
    if [[ -z "$k1" || -z "$k2" ]]; then rc_fail "risky-buyer: випуск ключів API" "manage.py не віддав ключ"; return; fi
    rc_http GET "$base/v1/whoami" --header "Authorization: Bearer $k1"
    rc_expect "risky-buyer: ключ розпізнається (whoami)" 200 'rc-verify-owner.test'

    local auth=(--header "Authorization: Bearer $k1") cur=0
    n=0
    while :; do     # список іде сторінками; після циклу cursor стоїть на останній зміні
        rc_http GET "$base/v1/entries?cursor=$cur" "${auth[@]}"
        [[ "$RC_CODE" == 200 ]] || break
        n=$((n + $(rc_json 'sum(e["status"] == "active" for e in d["entries"])')))
        cur=$(rc_json 'd["cursor"]')
        [[ "$(rc_json 'd["has_more"]')" == True ]] || break
    done
    ph=$(rc_sqlite_ro $DB "select count(*) from entries where status='active'")
    [[ "$RC_CODE" == 200 && "$n" == "$ph" ]] && rc_ok "risky-buyer: список за ключем ($n) збігається з базою" || rc_fail "risky-buyer: список за ключем" "код $RC_CODE, API=$n база=$ph"

    uid=rcverify$(date +%s)
    rc_http POST "$base/v1/entries" --header "Authorization: Bearer $k1" \
        --json "{\"entries\":[{\"uuid\":\"$uid\",\"phone\":\"+380 50 123 4567\",\"name\":\"RC Verify Buyer\",\"reason\":\"fake\",\"note\":\"rc-verify\"}]}"
    rc_expect "risky-buyer: додавання запису до чорного списку" 200 '"upserted": ?1'
    rc_http GET "$base/v1/entries?cursor=$cur" "${auth[@]}"
    [[ "$(rc_json "[(e['phone_norm'],e['source_site'],e['status']) for e in d['entries'] if e['uuid']=='$uid']")" == "[('501234567', 'rc-verify-owner.test', 'active')]" ]] \
        && rc_ok "risky-buyer: запис читається назад (телефон нормалізовано, власник проставлено)" \
        || rc_fail "risky-buyer: запис читається назад" "запису нема або поля не ті"

    rc_http POST "$base/v1/entries" --header "Authorization: Bearer $k2" --json "{\"entries\":[{\"uuid\":\"$uid\",\"phone\":\"0509999999\",\"note\":\"hijack\"}]}"
    rc_http DELETE "$base/v1/entries/$uid" --header "Authorization: Bearer $k2"
    [[ "$(rc_sqlite_ro $DB "select phone_norm||'/'||status from entries where uuid='$uid'")" == "501234567/active" ]] \
        && rc_ok "risky-buyer: чужий ключ не змінює і не видаляє чужий запис" || rc_fail "risky-buyer: чужий ключ змінив чужий запис" "запис змінено"

    rc_http DELETE "$base/v1/entries/$uid" --header "Authorization: Bearer $k1"; rc_expect "risky-buyer: видалення власного запису" 200
    rc_http GET "$base/v1/entries?cursor=$cur" "${auth[@]}"
    [[ "$(rc_json "[(e['status'],e['phone_norm'],e['name_norm']) for e in d['entries'] if e['uuid']=='$uid']")" == "[('removed', '', '')]" ]] \
        && rc_ok "risky-buyer: видалений запис іде магазинам як removed, без даних людини" || rc_fail "risky-buyer: видалений запис" "лишився у списку"
    [[ "$(rc_sqlite_ro $DB "select status from entries where uuid='$uid'")" == removed ]] \
        && rc_ok "risky-buyer: видалення лишає позначку removed для синхронізації" || rc_fail "risky-buyer: позначка removed" "статус не removed"

    n=$(rc_sqlite_ro $DB 'select count(*) from appeals')
    rc_http POST "$base/v1/appeal" --json '{"name":"rc-verify","phone":"0501234567","message":"rc-verify appeal"}'
    rc_expect "risky-buyer: звернення про видалення" 200 '"ok"'
    rc_http POST "$base/v1/appeal" --json '{"name":"rc-verify-bot","website":"spam"}'
    [[ "$(rc_sqlite_ro $DB 'select count(*) from appeals')" == $((n+1)) ]] \
        && rc_ok "risky-buyer: звернення збережено, пастка для ботів його не пускає" || rc_fail "risky-buyer: збереження звернень" "кількість звернень не $((n+1))"
}

ct_main "$@"
