#!/usr/bin/env bash
#
# This file is part of Sw5CommunitySecurity. (c) HQ GmbH, licensed under the
# GNU General Public License v3.0 (GPL-3.0-only), see LICENSE.
#
# Integration test against a Shopware 5 installation with this plugin
# installed and activated. Runs Shopware in PHP's built-in web server, checks
# the security headers of real responses and that configuration changes and
# deactivation take effect.
#
# The web server is restarted after every change made via bin/console: if
# APCu is available, Shopware caches the plugin configuration in the web
# server's own memory, which a CLI "sw:cache:clear" cannot reach.
#
# The template guard checks log in to the backend and need a backend user
# and the id of an existing mail template, passed as environment variables:
#   SW_ADMIN_USER, SW_ADMIN_PASSWORD, SW_TEST_MAIL_ID
# All template markers used are harmless; only the JavaScript escaping check
# renders a plain text marker.
#
# Usage: bin/integration-test.sh <shopware-root> <port> [server-log-file]
#   e.g. bin/integration-test.sh /var/www/shopware 8000

set -euo pipefail

readonly PLUGIN_NAME="Sw5CommunitySecurity"

if [[ $# -lt 2 || $# -gt 3 ]]; then
    echo "Usage: $0 <shopware-root> <port> [server-log-file]" >&2
    exit 2
fi

: "${SW_ADMIN_USER:?SW_ADMIN_USER must be set}"
: "${SW_ADMIN_PASSWORD:?SW_ADMIN_PASSWORD must be set}"
: "${SW_TEST_MAIL_ID:?SW_TEST_MAIL_ID must be set}"

script_dir="$(cd "$(dirname "$0")" && pwd)"
shopware_root="$1"
port="$2"
server_log="${3:-/dev/null}"
base_url="http://127.0.0.1:${port}"
headers_file="$(mktemp)"
raw_headers_file="$(mktemp)"
cookie_jar="$(mktemp)"
backend_response="$(mktemp)"
upload_dir="$(mktemp -d)"
csrf_token=""
server_pid=""

stop_server() {
    if [[ -n "${server_pid}" ]]; then
        kill "${server_pid}" 2>/dev/null || true
        wait "${server_pid}" 2>/dev/null || true
        server_pid=""
    fi
}

cleanup() {
    stop_server
    rm -f "${headers_file}" "${raw_headers_file}" "${cookie_jar}" "${backend_response}"
    rm -rf "${upload_dir}"
}
trap cleanup EXIT

start_server() {
    stop_server
    (cd "${shopware_root}" && exec php -S "127.0.0.1:${port}" shopware.php) >> "${server_log}" 2>&1 &
    server_pid=$!
    for _ in $(seq 1 30); do
        if curl -s -o /dev/null "${base_url}/"; then
            return 0
        fi
        sleep 1
    done
    echo "FAIL: web server did not start on port ${port}" >&2
    exit 1
}

console() {
    (cd "${shopware_root}" && php bin/console "$@" --no-interaction)
}

# Without a shop option Shopware uses the default shop. "--shopId" is not
# used: Shopware 5.6.10 reads the "--shop" option instead
# (engine/Shopware/Commands/PluginConfigSetCommand.php, v5.6.10).
set_config() {
    console sw:plugin:config:set "${PLUGIN_NAME}" "$1" "$2"
}

# Clears Shopware's caches and restarts the web server so no process memory
# (APCu) keeps stale configuration.
apply_changes() {
    console sw:cache:clear
    start_server
}

# Fetches a URL and stores normalised headers ("name: value", lower-case name).
fetch() {
    local url="$1" status
    status="$(curl -sS --max-time 180 -o /dev/null -D "${raw_headers_file}" -w '%{http_code}' "${url}")"
    tr -d '\r' < "${raw_headers_file}" \
        | awk -F': ' 'NF >= 2 { printf "%s: %s\n", tolower($1), substr($0, length($1) + 3) }' > "${headers_file}"
    echo "GET ${url} -> HTTP ${status}"
    if [[ "${status}" != "200" ]]; then
        echo "FAIL: expected HTTP 200" >&2
        cat "${headers_file}" >&2
        exit 1
    fi
}

expect_header() {
    local name="$1" expected="$2" actual
    actual="$(grep -i "^${name}: " "${headers_file}" | head -n 1 | cut -d' ' -f2- || true)"
    if [[ "${actual}" != "${expected}" ]]; then
        echo "FAIL: ${name} expected '${expected}', got '${actual:-<missing>}'" >&2
        echo "--- response headers ---" >&2
        cat "${headers_file}" >&2
        exit 1
    fi
    echo "  ok: ${name}: ${expected}"
}

expect_no_header() {
    local name="$1"
    if grep -qi "^${name}: " "${headers_file}"; then
        echo "FAIL: ${name} must not be sent, got '$(grep -i "^${name}: " "${headers_file}")'" >&2
        exit 1
    fi
    echo "  ok: no ${name}"
}

backend_login() {
    : > "${cookie_jar}"
    curl -sS --max-time 60 -c "${cookie_jar}" -b "${cookie_jar}" -o "${backend_response}" \
        --data-urlencode "username=${SW_ADMIN_USER}" \
        --data-urlencode "password=${SW_ADMIN_PASSWORD}" \
        "${base_url}/backend/Login/login"
    if ! grep -q '"success":true' "${backend_response}"; then
        echo "FAIL: backend login failed" >&2
        exit 1
    fi
    csrf_token="$(curl -sS --max-time 60 -c "${cookie_jar}" -b "${cookie_jar}" -o /dev/null -D - \
        "${base_url}/backend/CSRFToken/generate" | tr -d '\r' | awk -F': ' 'tolower($1) == "x-csrf-token" { print $2 }')"
    if [[ -z "${csrf_token}" ]]; then
        echo "FAIL: no CSRF token received" >&2
        exit 1
    fi
    echo "  ok: backend login"
}

# backend_post <path> <curl args...>: POST to the backend, response body in ${backend_response}
backend_post() {
    local path="$1"
    shift
    curl -sS --max-time 120 -c "${cookie_jar}" -b "${cookie_jar}" -o "${backend_response}" \
        -H "X-CSRF-Token: ${csrf_token}" -H "X-Requested-With: XMLHttpRequest" \
        "$@" "${base_url}/backend/${path}"
}

# backend_app <Controller> <file>: Ext JS view as the backend loads it, body in ${backend_response}
backend_app() {
    curl -sS --max-time 60 -c "${cookie_jar}" -b "${cookie_jar}" -o "${backend_response}" \
        -H "X-CSRF-Token: ${csrf_token}" "${base_url}/backend/$1/load?file=$2"
}

expect_backend_app() {
    local label="$1" expected="$2"
    if ! grep -qF -- "${expected}" "${backend_response}"; then
        echo "FAIL: ${label}: '${expected}' missing, got: $(head -c 300 "${backend_response}")" >&2
        exit 1
    fi
    echo "  ok: ${label}"
}

expect_backend_success() {
    local label="$1"
    if ! grep -q '"success":true' "${backend_response}"; then
        echo "FAIL: ${label}: expected success, got: $(head -c 500 "${backend_response}")" >&2
        exit 1
    fi
    echo "  ok: ${label}"
}

expect_guard_rejection() {
    local label="$1"
    if ! grep -q '"success":false' "${backend_response}" || ! grep -q 'Community Security Guard' "${backend_response}"; then
        echo "FAIL: ${label}: expected rejection by the template guard, got: $(head -c 500 "${backend_response}")" >&2
        exit 1
    fi
    echo "  ok: ${label}"
}

start_server

echo "== 0. Scan of the fresh installation finds nothing"
console sw5cs:template-guard:scan
echo "  ok: no findings in Shopware's own templates and settings"

echo "== 1. Default configuration (frontend)"
fetch "${base_url}/"
expect_header x-content-type-options "nosniff"
expect_header x-frame-options "SAMEORIGIN"
expect_header referrer-policy "strict-origin-when-cross-origin"
expect_header permissions-policy "camera=(), microphone=(), usb=()"
expect_no_header strict-transport-security # plain HTTP: HSTS must never be sent
expect_no_header content-security-policy # off by default
expect_no_header content-security-policy-report-only

echo "== 2. Default configuration (widgets)"
fetch "${base_url}/widgets/index/menu"
expect_header x-content-type-options "nosniff"

echo "== 3. Changed configuration is applied"
set_config headerXFrameOptions DENY
set_config headerReferrerPolicy no-referrer
apply_changes
fetch "${base_url}/"
expect_header x-frame-options "DENY"
expect_header referrer-policy "no-referrer"

echo "== 3b. Content-Security-Policy and Permissions-Policy"
default_csp="default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; font-src 'self' data:; frame-src 'self' https://www.youtube-nocookie.com; object-src 'none'; base-uri 'self'; frame-ancestors 'self'"
set_config headerCspMode report-only
set_config headerCspReportUri "https://csp-report.example.org/report"
apply_changes
fetch "${base_url}/"
expect_header content-security-policy-report-only "${default_csp}; report-uri https://csp-report.example.org/report"
expect_no_header content-security-policy
set_config headerCspMode enforce
set_config headerCspPolicy "default-src 'self'; img-src 'self' data:"
set_config headerCspReportUri ""
set_config headerPermissionsPolicy "camera=(), geolocation=(self)"
apply_changes
fetch "${base_url}/"
expect_header content-security-policy "default-src 'self'; img-src 'self' data:"
expect_no_header content-security-policy-report-only
expect_header permissions-policy "camera=(), geolocation=(self)"
set_config headerCspPolicy "default-src 'self', script-src *"
set_config headerPermissionsPolicy "camera"
apply_changes
fetch "${base_url}/"
expect_no_header content-security-policy # invalid policy is not sent
expect_no_header permissions-policy
set_config headerCspMode off
set_config headerCspPolicy "${default_csp}"
set_config headerPermissionsPolicy "camera=(), microphone=(), usb=()"
apply_changes

echo "== 4. Module switch disables all headers"
set_config securityHeadersEnabled false
apply_changes
fetch "${base_url}/"
expect_no_header x-content-type-options
expect_no_header x-frame-options
expect_no_header referrer-policy
expect_no_header permissions-policy

echo "== 4b. Saving the configuration in the backend takes effect without clearing caches"
set_config securityHeadersEnabled true
set_config headerXFrameOptions SAMEORIGIN
apply_changes
fetch "${base_url}/"
expect_header x-frame-options "SAMEORIGIN"
element_id="$(php "${script_dir}/../Tests/Integration/config-element-id.php" "${shopware_root}" headerXFrameOptions)"
backend_login
backend_post Config/saveForm --data-urlencode "id=0" --data-urlencode "name=${PLUGIN_NAME}" \
    --data-urlencode "elements[0][id]=${element_id}" --data-urlencode "elements[0][name]=headerXFrameOptions" \
    --data-urlencode "elements[0][type]=select" --data-urlencode "elements[0][scope]=1" \
    --data-urlencode "elements[0][value]=SAMEORIGIN" \
    --data-urlencode "elements[0][values][0][shopId]=1" --data-urlencode "elements[0][values][0][value]=DENY"
expect_backend_success "plugin configuration saved in the backend"
fetch "${base_url}/"
expect_header x-frame-options "DENY"
set_config headerXFrameOptions SAMEORIGIN
apply_changes

echo "== 5. Template guard (backend)"
set_config securityHeadersEnabled true
apply_changes
backend_login
backend_post Mail/verifySmarty --data-urlencode "id=${SW_TEST_MAIL_ID}" --data-urlencode "value=Hallo"
expect_backend_success "safe template passes the Smarty check"
backend_post Mail/verifySmarty --data-urlencode "id=${SW_TEST_MAIL_ID}" \
    --data-urlencode 'value={fetch file="sw5cs-integration-marker.txt"}'
expect_guard_rejection "Smarty check with {fetch} is rejected"
backend_post Mail/updateMail --data-urlencode "id=${SW_TEST_MAIL_ID}" \
    --data-urlencode 'content={extends file="sw5cs-integration-marker.tpl"}'
expect_guard_rejection "saving a mail template with {extends} is rejected"
backend_post Translation/saveTranslation --data-urlencode "type=config_mails" \
    --data-urlencode "key=${SW_TEST_MAIL_ID}" --data-urlencode "language=1" \
    --data-urlencode 'data[content]={function name="sw5cs marker"}x{/function}'
expect_guard_rejection "saving a mail translation with an invalid {function} name is rejected"
backend_post ProductFeed/saveFeed --data-urlencode "name=sw5cs integration marker" \
    --data-urlencode "header=id" --data-urlencode 'body={fetch file="sw5cs-integration-marker.txt"}'
expect_guard_rejection "saving a product export with {fetch} is rejected"
backend_post NewsletterManager/createNewsletter --data-urlencode 'subject={fetch file="sw5cs-integration-marker.txt"}' \
    --data-urlencode "senderMail=sw5cs-marker@example.org" --data-urlencode "senderName=sw5cs marker"
expect_guard_rejection "saving a newsletter with {fetch} in the subject is rejected"
backend_post NewsletterManager/createNewsletter --data-urlencode "subject=sw5cs marker" \
    --data-urlencode 'containers[0][text][0][content]={extends file="sw5cs-integration-marker.tpl"}'
expect_guard_rejection "saving a newsletter with {extends} in a text container is rejected"
backend_post Config/saveForm --data-urlencode "elements[0][id]=0" --data-urlencode "elements[0][name]=routerarticletemplate" \
    --data-urlencode "elements[0][values][0][shopId]=1" \
    --data-urlencode 'elements[0][values][0][value]={fetch file="sw5cs-integration-marker.txt"}'
expect_guard_rejection "saving an SEO template with {fetch} is rejected"
backend_post Config/saveForm --data-urlencode "elements[0][id]=0" --data-urlencode "elements[0][name]=emailheaderhtml" \
    --data-urlencode "elements[0][values][0][shopId]=1" \
    --data-urlencode 'elements[0][values][0][value]={include file=$sw5csIntegrationMarker}'
expect_guard_rejection "saving the mail header with {include} from a variable is rejected"
backend_post Config/saveValues --data-urlencode "_repositoryClass=document" --data-urlencode "id=1" \
    --data-urlencode "elements[0][id]=1" --data-urlencode 'elements[0][value]={math equation=$sw5csIntegrationMarker}'
expect_guard_rejection "saving a document box with {math} from a variable is rejected"
backend_post Config/saveValues --data-urlencode "_repositoryClass=country" --data-urlencode "id=2" \
    --data-urlencode 'notice={extends file="sw5cs-integration-marker.tpl"}'
expect_guard_rejection "saving a country notice with {extends} is rejected"
backend_post Payment/updatePayments --data-urlencode "id=4" \
    --data-urlencode 'additionalDescription={fetch file="sw5cs-integration-marker.txt"}'
expect_guard_rejection "saving a payment description with {fetch} is rejected"
backend_post Translation/saveTranslation --data-urlencode "type=documents" --data-urlencode "key=1" \
    --data-urlencode "language=2" --data-urlencode 'data[1][Body_Value]={fetch file="sw5cs-integration-marker.txt"}'
expect_guard_rejection "saving a document box translation with {fetch} is rejected"
backend_post Mail/verifySmarty --data-urlencode "id=${SW_TEST_MAIL_ID}" --data-urlencode 'value={Sw5csIntegrationMarker::VALUE}'
expect_guard_rejection "Smarty check with static class access is rejected"
backend_post Snippet/createSnippet --data-urlencode "namespace=sw5cs/integration" --data-urlencode "name=marker" \
    --data-urlencode "shopId=1" --data-urlencode "localeId=1" --data-urlencode 'value={extends file="sw5cs-integration-marker.tpl"}'
expect_guard_rejection "saving a snippet with {extends} is rejected"
backend_post Snippet/createSnippet --data-urlencode "namespace=sw5cs/integration" --data-urlencode "name=marker" \
    --data-urlencode "shopId=1" --data-urlencode "localeId=1" --data-urlencode 'value=a" b=Sw5csIntegrationMarker::VALUE c="'
expect_guard_rejection "saving a snippet with static class access after a quote is rejected"
backend_post Snippet/createSnippet --data-urlencode "namespace=sw5cs/integration" --data-urlencode "name=marker" \
    --data-urlencode "shopId=1" --data-urlencode "localeId=1" --data-urlencode 'value=Text {$sw5csIntegrationMarker|cat:"'
expect_guard_rejection "saving a snippet with an open tag is rejected"
printf 'namespace;name;de_DE\nsw5cs/integration;marker;"a"" b=Sw5csIntegrationMarker::VALUE"\n' > "${upload_dir}/snippets.csv"
backend_post Snippet/importSnippet -F "file=@${upload_dir}/snippets.csv"
expect_guard_rejection "importing a snippet with static class access after a quote is rejected"
backend_post Mail/verifySmarty --data-urlencode "id=${SW_TEST_MAIL_ID}" --data-urlencode 'value={action module=backend controller=index}'
expect_guard_rejection "Smarty check with {action} for another area is rejected"
backend_post Mail/verifySmarty --data-urlencode "id=${SW_TEST_MAIL_ID}" --data-urlencode 'value={$smarty.server.SW5CS_MARKER}'
expect_guard_rejection "Smarty check with a server value is rejected"
printf 'namespace;name;de_DE\nsw5cs/integration;marker;{fetch file="sw5cs-integration-marker.txt"}\n' > "${upload_dir}/snippets.csv"
backend_post Snippet/importSnippet -F "file=@${upload_dir}/snippets.csv"
expect_guard_rejection "importing snippets with {fetch} is rejected"
backend_post Emotion/save --data-urlencode "name=sw5cs integration marker" \
    --data-urlencode 'elements[0][data][0][value]={Sw5csIntegrationMarker::VALUE}'
expect_guard_rejection "saving a shopping world with static class access is rejected"
backend_post Translation/saveTranslation --data-urlencode "type=emotionElement" --data-urlencode "key=1" \
    --data-urlencode "language=2" --data-urlencode 'data[smarty]={fetch file="sw5cs-integration-marker.txt"}'
expect_guard_rejection "saving a shopping world element translation with {fetch} is rejected"
backend_post Translation/saveTranslation --data-urlencode "type=Documents" --data-urlencode "key=1" \
    --data-urlencode "language=2" --data-urlencode 'data[1][Body_Value]={fetch file="sw5cs-integration-marker.txt"}'
expect_guard_rejection "a translation type in another spelling is inspected too"
printf 'namespace;name;de_DE\nsw5cs/integration;marker;"&#123;fetch file='"'"'sw5cs-integration-marker.txt'"'"'&#125;"\n' > "${upload_dir}/snippets-entities.csv"
backend_post Snippet/importSnippet -F "file=@${upload_dir}/snippets-entities.csv"
expect_guard_rejection "importing snippets with an entity-encoded {fetch} is rejected"
emotion_translations="$(php -r 'echo json_encode([["objecttype" => "config_mails", "objectkey" => "1", "objectlanguage" => "2", "objectdata" => serialize(["content" => "{fetch file=\"sw5cs-integration-marker.txt\"}"])]]);')"
backend_post Emotion/importTranslations --data-urlencode "emotionId=1" --data-urlencode "autoMapping=0" \
    --data-urlencode "emotionTranslations=${emotion_translations}"
expect_guard_rejection "importing shopping world translations with {fetch} is rejected"
backend_post Widgets/sendMailToMerchant --data-urlencode "userId=1" --data-urlencode "toMail=sw5cs-marker@example.org" \
    --data-urlencode "fromMail=sw5cs-marker@example.org" --data-urlencode "fromName=sw5cs marker" --data-urlencode "subject=sw5cs marker" \
    --data-urlencode 'content={fetch file="sw5cs-integration-marker.txt"}'
expect_guard_rejection "a mail to a merchant with {fetch} is rejected"
backend_post ContentTypeManager/update --data-urlencode "internalName=sw5csmarker" \
    --data-urlencode 'seoUrlTemplate={fetch file="sw5cs-integration-marker.txt"}'
expect_guard_rejection "a content type with {fetch} in the SEO URL template is rejected"

# The CI backend user has the locale de_DE: messages come from the plugin's snippets.
backend_post Mail/verifySmarty --data-urlencode "id=${SW_TEST_MAIL_ID}" --data-urlencode 'value={fetch file="sw5cs-integration-marker.txt"}'
expect_guard_rejection "rejection message"
if ! grep -q 'Smarty-Konstrukte' "${backend_response}" || grep -q 'The template contains' "${backend_response}"; then
    echo "FAIL: rejection message does not come from the German snippet: $(head -c 500 "${backend_response}")" >&2
    exit 1
fi
echo "  ok: rejection message from the German snippet"

echo "== 5b. Upload hardening (backend)"
printf 'sw5cs integration marker\n' > "${upload_dir}/sw5cs-marker.phar"
printf 'sw5cs integration marker\n' > "${upload_dir}/sw5cs-marker.phar.jpg"
printf 'GIF89a sw5cs integration marker __HALT_COMPILER();\n' > "${upload_dir}/sw5cs-marker.gif"
printf '%%PDF-1.4 sw5cs harmless upload\n' > "${upload_dir}/sw5cs-harmless.pdf"
backend_post MediaManager/upload -F "fileId=@${upload_dir}/sw5cs-marker.phar"
expect_guard_rejection "media upload of a .phar file is rejected"
backend_post MediaManager/upload -F "fileId=@${upload_dir}/sw5cs-marker.phar.jpg"
expect_guard_rejection "media upload with double extension .phar.jpg is rejected"
backend_post MediaManager/upload -F "fileId=@${upload_dir}/sw5cs-marker.gif"
expect_guard_rejection "media upload containing a PHAR marker is rejected"
backend_post Article/uploadEsdFile -F "fileId=@${upload_dir}/sw5cs-marker.phar"
expect_guard_rejection "ESD upload of a .phar file is rejected"
backend_post MediaManager/upload -F "fileId=@${upload_dir}/sw5cs-harmless.pdf"
expect_backend_success "harmless media upload is accepted"

echo "== 5c. Rejections are logged without content"
plugin_logs=("${shopware_root}"/var/log/sw5_community_security_*.log)
if [[ ! -f "${plugin_logs[0]}" ]]; then
    echo "FAIL: no plugin log file in var/log" >&2
    ls -la "${shopware_root}/var/log" >&2
    exit 1
fi
if ! grep -q 'Template guard rejected a template' "${plugin_logs[@]}" || ! grep -q 'Upload guard rejected a file' "${plugin_logs[@]}"; then
    echo "FAIL: rejections are not logged" >&2
    exit 1
fi
if grep -qiE 'sw5cs-integration-marker|sw5cs-marker|Sw5csIntegrationMarker|ci-admin|127\.0\.0\.1' "${plugin_logs[@]}"; then
    echo "FAIL: plugin log contains template content, file names, user names or IP addresses" >&2
    exit 1
fi
echo "  ok: rejections logged with rules and extensions only"

echo "== 5d. JavaScript escaping (compiled templates)"
php "${script_dir}/../Tests/Integration/javascript-escape.php" "${shopware_root}" hardened
set_config javaScriptEscapeEnabled false
apply_changes
php "${script_dir}/../Tests/Integration/javascript-escape.php" "${shopware_root}" legacy
set_config javaScriptEscapeEnabled true
apply_changes
php "${script_dir}/../Tests/Integration/javascript-escape.php" "${shopware_root}" hardened

echo "== 5e. Security check (console and backend)"
php "${script_dir}/../Tests/Integration/acl-resource.php" "${shopware_root}" present
check_output="$(mktemp)"
set +e
console sw5cs:security-check > "${check_output}" 2>&1
check_exit=$?
set -e
check_rows="$(grep -cE '^ +(OK|INFO|WARNING|ERROR) +' "${check_output}" || true)"
if [[ "${check_rows}" != "23" ]]; then
    echo "FAIL: security check: expected 23 result rows, got ${check_rows}" >&2
    cat "${check_output}" >&2
    exit 1
fi
expected_exit=0
if grep -qE '^ +ERROR +' "${check_output}"; then
    expected_exit=1
fi
if [[ "${check_exit}" != "${expected_exit}" ]]; then
    echo "FAIL: security check: exit code ${check_exit}, expected ${expected_exit}" >&2
    cat "${check_output}" >&2
    exit 1
fi
rm -f "${check_output}"
echo "  ok: console: 23 checks, exit code ${check_exit}"

check_page="$(mktemp)"
# fetch_check_page [curl args...]: GET the backend page with the current session
fetch_check_page() {
    check_status="$(curl -sS --max-time 120 -c "${cookie_jar}" -b "${cookie_jar}" -o "${check_page}" -w '%{http_code}' "$@" "${base_url}/backend/Sw5csSecurityCheck")"
}
: > "${cookie_jar}"
fetch_check_page
if grep -q 'data-check=' "${check_page}"; then
    echo "FAIL: security check page is shown without backend login" >&2
    exit 1
fi
echo "  ok: no results without backend login (HTTP ${check_status})"
backend_login
fetch_check_page
if [[ "${check_status}" != "200" || "$(grep -c 'data-check=' "${check_page}")" != "23" ]]; then
    echo "FAIL: security check page: HTTP ${check_status}, expected 23 rows" >&2
    head -c 2000 "${check_page}" >&2
    exit 1
fi
grep -q '<tr class="ok" data-check="trusted_proxies">' "${check_page}" || { echo "FAIL: trusted_proxies not ok" >&2; exit 1; }
grep -q '<tr class="ok" data-check="protection_files">' "${check_page}" || { echo "FAIL: protection files of the fresh installation not ok" >&2; exit 1; }
grep -q '<tr class="ok" data-check="template_trusted_uri">' "${check_page}" || { echo "FAIL: trusted template addresses of the fresh installation not ok" >&2; exit 1; }
if grep -q 'data-action="restore-protection-files"' "${check_page}"; then
    echo "FAIL: restore button shown although no protection file is missing" >&2
    exit 1
fi
echo "  ok: backend page with 23 checks"
fetch_check_page -H 'X-Forwarded-Host: sw5cs-integration.invalid'
if [[ "$(php "${script_dir}/../Tests/Integration/http-cache.php" "${shopware_root}")" == "enabled" ]]; then
    # The HTTP cache removes forwarding headers from untrusted addresses before the controller runs.
    grep -q '<tr class="ok" data-check="trusted_proxies">' "${check_page}" || { echo "FAIL: forwarding header must be removed by the HTTP cache" >&2; exit 1; }
    echo "  ok: HTTP cache removes the forwarding header from an untrusted address"
else
    grep -q '<tr class="warning" data-check="trusted_proxies">' "${check_page}" || { echo "FAIL: forwarded header from untrusted source not reported" >&2; exit 1; }
    echo "  ok: forwarding header from an untrusted address is reported"
fi

echo "== 5f. Protection files are restored"
protection_files=(var/log/.htaccess vendor/.htaccess engine/Library/.htaccess)
remove_protection_files() {
    for file in "${protection_files[@]}"; do
        rm -f "${shopware_root}/${file}"
    done
}
expect_protection_files() {
    local label="$1" file
    for file in "${protection_files[@]}"; do
        if [[ ! -f "${shopware_root}/${file}" ]] || ! grep -q 'Require all denied' "${shopware_root}/${file}"; then
            echo "FAIL: ${label}: ${file} missing or without deny rule" >&2
            exit 1
        fi
    done
    echo "  ok: ${label}"
}
expect_no_protection_files() {
    local label="$1" file
    for file in "${protection_files[@]}"; do
        if [[ -e "${shopware_root}/${file}" ]]; then
            echo "FAIL: ${label}: ${file} was created" >&2
            exit 1
        fi
    done
    echo "  ok: ${label}"
}
# Keeps the shop's own files to put them back at the end.
protection_backup="$(mktemp -d)"
for file in "${protection_files[@]}"; do
    mkdir -p "${protection_backup}/$(dirname "${file}")"
    cp "${shopware_root}/${file}" "${protection_backup}/${file}"
done

remove_protection_files
fetch_check_page
grep -q '<tr class="warning" data-check="protection_files">' "${check_page}" || { echo "FAIL: missing protection files not reported" >&2; exit 1; }
grep -q 'data-action="restore-protection-files"' "${check_page}" || { echo "FAIL: restore button missing" >&2; exit 1; }
echo "  ok: missing files reported, restore button shown"

console sw5cs:protection-files:restore
expect_protection_files "restored by the console command"
# PHP's built-in web server ignores .htaccess, so only the rules are checked.
grep -q '<FilesMatch "\\.php\$">' "${shopware_root}/engine/Library/.htaccess" || { echo "FAIL: engine/Library must only deny PHP files" >&2; exit 1; }
echo "  ok: engine/Library denies PHP files only"

remove_protection_files
backend_post Cache/clearCache --data 'cache[frontend]=on'
expect_backend_success "backend: clear frontend caches"
expect_protection_files "restored automatically when the HTTP cache is cleared"

set_config protectionFilesAutoRestore false
apply_changes
backend_login
remove_protection_files
backend_post Cache/clearCache --data 'cache[frontend]=on'
expect_backend_success "backend: clear frontend caches"
expect_no_protection_files "not restored automatically when switched off"

restore_url="${base_url}/backend/Sw5csSecurityCheck/restoreProtectionFiles"
curl -sS --max-time 60 -c "${cookie_jar}" -b "${cookie_jar}" -o /dev/null "${restore_url}"
curl -sS --max-time 60 -c "${cookie_jar}" -b "${cookie_jar}" -o /dev/null --data '__csrf_token=invalid' "${restore_url}"
expect_no_protection_files "backend: GET and an invalid CSRF token change nothing"

fetch_check_page
page_token="$(sed -n 's/.*name="__csrf_token" value="\([^"]*\)".*/\1/p' "${check_page}" | head -n 1)"
if [[ -z "${page_token}" ]]; then
    echo "FAIL: restore form without CSRF token" >&2
    exit 1
fi
restore_location="$(curl -sS --max-time 60 -c "${cookie_jar}" -b "${cookie_jar}" -o /dev/null -D - \
    --data-urlencode "__csrf_token=${page_token}" "${restore_url}" | tr -d '\r' | awk -F': ' 'tolower($1) == "location" { print $2 }')"
case "${restore_location}" in
    # Enlight builds route parameters into the path: .../index/result/done
    */result/done|*result=done*) ;;
    *) echo "FAIL: restore did not redirect with result=done (Location: ${restore_location:-<none>})" >&2; exit 1 ;;
esac
expect_protection_files "restored from the backend page"
fetch_check_page
grep -q '<tr class="ok" data-check="protection_files">' "${check_page}" || { echo "FAIL: protection files still reported as missing" >&2; exit 1; }
if ! grep -q 'Missing protection files were restored' "${plugin_logs[@]}"; then
    echo "FAIL: restoring is not logged" >&2
    exit 1
fi
echo "  ok: restoring is logged"

set_config protectionFilesAutoRestore true
apply_changes
for file in "${protection_files[@]}"; do
    cp "${protection_backup}/${file}" "${shopware_root}/${file}"
done
rm -rf "${protection_backup}" "${check_page}"

echo "== 5g. Customer sessions"
php "${script_dir}/../Tests/Integration/table.php" "${shopware_root}" s_plugin_sw5cs_customer_login present
customer_email="sw5cs-integration@example.com"
customer_password="$(openssl rand -hex 16)"
php "${script_dir}/../Tests/Integration/customer.php" "${shopware_root}" "${customer_email}" "${customer_password}"
jar_a="$(mktemp)"
jar_b="$(mktemp)"
customer_page="$(mktemp)"
# frontend_login <cookie-jar>: new session, then login (XHR requests skip the frontend CSRF check)
frontend_login() {
    : > "$1"
    curl -sS --max-time 60 -c "$1" -b "$1" -o /dev/null "${base_url}/account"
    curl -sS --max-time 60 -c "$1" -b "$1" -o /dev/null -H 'X-Requested-With: XMLHttpRequest' \
        --data-urlencode "email=${customer_email}" --data-urlencode "password=${customer_password}" "${base_url}/account/login"
}
# expect_customer <cookie-jar> <logged-in|logged-out> <label>
expect_customer() {
    curl -sS --max-time 60 -c "$1" -b "$1" -o "${customer_page}" "${base_url}/account"
    local state="logged-out"
    if grep -q 'account--welcome' "${customer_page}"; then
        state="logged-in"
    fi
    if [[ "${state}" != "$2" ]]; then
        echo "FAIL: $3: expected $2, got ${state}" >&2
        exit 1
    fi
    echo "  ok: $3"
}

frontend_login "${jar_a}"
expect_customer "${jar_a}" logged-in "customer can log in"
frontend_login "${jar_b}"
expect_customer "${jar_a}" logged-in "option off (default): older session stays logged in"
expect_customer "${jar_b}" logged-in "option off (default): newer session logged in"

set_config customerSessionSingleLogin true
apply_changes
frontend_login "${jar_a}"
expect_customer "${jar_a}" logged-in "single login: first session logged in"
frontend_login "${jar_b}"
expect_customer "${jar_b}" logged-in "single login: second session logged in"
expect_customer "${jar_a}" logged-out "single login: first session logged out"
expect_customer "${jar_b}" logged-in "single login: second session stays logged in"
set_config customerSessionSingleLogin false
apply_changes

# session_cookie_header: Set-Cookie header of the session cookie of a new session
session_cookie_header() {
    curl -sS --max-time 60 -o /dev/null -D - "${base_url}/" | tr -d '\r' | grep -i '^set-cookie: session-' | head -n 1
}
if session_cookie_header | grep -qi 'samesite'; then
    echo "FAIL: SameSite set although the option is off" >&2
    exit 1
fi
echo "  ok: SameSite not set by default"
for same_site in lax strict; do
    set_config customerSessionCookieSameSite "${same_site}"
    apply_changes
    if ! session_cookie_header | grep -qi "; *samesite=${same_site}"; then
        echo "FAIL: session cookie without SameSite=${same_site}: $(session_cookie_header)" >&2
        exit 1
    fi
    echo "  ok: session cookie with SameSite=${same_site}"
done
set_config customerSessionCookieSameSite off
apply_changes
rm -f "${jar_a}" "${jar_b}" "${customer_page}"

echo "== 5h. Backend accounts: two-factor login and password rules"
php "${script_dir}/../Tests/Integration/table.php" "${shopware_root}" s_plugin_sw5cs_backend_two_factor present
php "${script_dir}/../Tests/Integration/acl-resource.php" "${shopware_root}" present
tfa_user="ci-2fa"
tfa_password="$(openssl rand -hex 16)"
console sw:admin:create --name="CI 2FA" --email=ci-2fa@example.org --username="${tfa_user}" --password="${tfa_password}" --locale=de_DE
tfa_jar="$(mktemp)"
tfa_response="$(mktemp)"
tfa_page="$(mktemp)"
# tfa_login [code]: login of the second backend user; JSON answer in ${tfa_response}
tfa_login() {
    : > "${tfa_jar}"
    curl -sS --max-time 60 -c "${tfa_jar}" -b "${tfa_jar}" -o "${tfa_response}" \
        --data-urlencode "username=${tfa_user}" --data-urlencode "password=${tfa_password}" \
        --data-urlencode "sw5csTwoFactorCode=${1:-}" "${base_url}/backend/Login/login"
}
expect_tfa_login() {
    local expected="$1" label="$2"
    if ! grep -q "\"success\":${expected}" "${tfa_response}"; then
        echo "FAIL: ${label}: expected success=${expected}, got: $(head -c 300 "${tfa_response}")" >&2
        exit 1
    fi
    echo "  ok: ${label}"
}
# tfa_page_get / tfa_page_post <action> [curl args]: two-factor page of the second user
tfa_page_get() {
    curl -sS --max-time 60 -c "${tfa_jar}" -b "${tfa_jar}" -o "${tfa_page}" "${base_url}/backend/Sw5csTwoFactor"
    tfa_token="$(sed -n 's/.*name="__csrf_token" value="\([^"]*\)".*/\1/p' "${tfa_page}" | head -n 1)"
}
# Follows the redirect back to the page (Post/Redirect/Get), which shows the result.
tfa_page_post() {
    local action="$1"
    shift
    curl -sS --max-time 60 -L -c "${tfa_jar}" -b "${tfa_jar}" -o "${tfa_page}" --data-urlencode "__csrf_token=${tfa_token}" "$@" \
        "${base_url}/backend/Sw5csTwoFactor/${action}"
    tfa_token="$(sed -n 's/.*name="__csrf_token" value="\([^"]*\)".*/\1/p' "${tfa_page}" | head -n 1)"
}

# Like the backend's Ext JS loader: session cookie and CSRF token header, no login.
: > "${tfa_jar}"
load_token="$(curl -sS --max-time 60 -c "${tfa_jar}" -b "${tfa_jar}" -o /dev/null -D - "${base_url}/backend/CSRFToken/generate" \
    | tr -d '\r' | awk -F': ' 'tolower($1) == "x-csrf-token" { print $2 }')"
curl -sS --max-time 60 -c "${tfa_jar}" -b "${tfa_jar}" -H "X-CSRF-Token: ${load_token}" -o "${tfa_page}" \
    "${base_url}/backend/Login/load?file=view/main/form"
grep -q 'sw5csTwoFactorCode' "${tfa_page}" || { echo "FAIL: login form without two-factor field" >&2; head -c 500 "${tfa_page}" >&2; exit 1; }
echo "  ok: login form has the two-factor field"

tfa_login
expect_tfa_login true "login without second factor set up"
tfa_page_get
grep -q 'data-status="disabled"' "${tfa_page}" || { echo "FAIL: two-factor page: status not shown" >&2; head -c 1500 "${tfa_page}" >&2; exit 1; }
tfa_page_post start
tfa_secret="$(sed -n 's/.*data-secret="\([^"]*\)".*/\1/p' "${tfa_page}" | head -n 1 | tr -d ' ')"
if [[ ${#tfa_secret} -ne 32 ]]; then
    echo "FAIL: no secret shown during set-up" >&2
    exit 1
fi
grep -q "data-sw5cs-qr data-uri=\"otpauth://totp/[^\"]*secret=${tfa_secret}&amp;" "${tfa_page}" || { echo "FAIL: set-up page without QR code data" >&2; head -c 2500 "${tfa_page}" >&2; exit 1; }
# Both scripts of the QR code must come from the shop itself. The built-in
# PHP server routes every request through shopware.php and serves no static
# files, so the URL is mapped to the file below the Shopware root instead.
for tfa_script in 'lib/qrcode-generator/qrcode.js:Kazuhiko Arase' 'qr-code.js:data-sw5cs-qr'; do
    tfa_src="$(grep -o "src=\"[^\"]*sw5cs_two_factor/${tfa_script%%:*}\"" "${tfa_page}" | head -n 1 | sed 's/^src="//; s/"$//')"
    if [[ -z "${tfa_src}" ]]; then
        echo "FAIL: set-up page does not load ${tfa_script%%:*}" >&2
        exit 1
    fi
    tfa_path="${tfa_src#"${base_url}"}"
    if [[ "${tfa_path}" != /custom/plugins/Sw5CommunitySecurity/* ]]; then
        echo "FAIL: ${tfa_src} is not a local plugin file" >&2
        exit 1
    fi
    tfa_file="${shopware_root}${tfa_path%%\?*}"
    [[ -f "${tfa_file}" ]] && grep -q "${tfa_script#*:}" "${tfa_file}" || { echo "FAIL: ${tfa_src} does not point to the shipped script" >&2; exit 1; }
done
echo "  ok: set-up page shows the QR code with local scripts"
tfa_page_post confirm --data-urlencode "code=000000"
grep -q 'data-result="invalid_code"' "${tfa_page}" || { echo "FAIL: wrong set-up code accepted" >&2; head -c 1500 "${tfa_page}" >&2; exit 1; }
tfa_page_post confirm --data-urlencode "code=$(php "${script_dir}/../Tests/Integration/totp.php" "${tfa_secret}")"
grep -q 'data-result="enabled"' "${tfa_page}" && grep -q 'data-status="enabled"' "${tfa_page}" || { echo "FAIL: two-factor login not switched on" >&2; head -c 1500 "${tfa_page}" >&2; exit 1; }
echo "  ok: set-up with secret and code"

tfa_login
expect_tfa_login false "password without code is rejected"
grep -q '"sw5csTwoFactorRequired":true' "${tfa_response}" || { echo "FAIL: missing two-factor marker" >&2; exit 1; }
tfa_page_get
if grep -q 'data-status=' "${tfa_page}"; then
    echo "FAIL: rejected login still has a backend session" >&2
    exit 1
fi
echo "  ok: rejected login leaves no backend session"
tfa_login 000000
expect_tfa_login false "wrong code is rejected"
next_code="$(php "${script_dir}/../Tests/Integration/totp.php" "${tfa_secret}" 1)"
tfa_login "${next_code}"
expect_tfa_login true "password and valid code"
tfa_page_get
grep -q 'data-status="enabled"' "${tfa_page}" || { echo "FAIL: session with valid code is not logged in" >&2; head -c 1500 "${tfa_page}" >&2; exit 1; }
tfa_page_post start
if grep -q 'data-secret=' "${tfa_page}"; then
    echo "FAIL: an existing second factor can be replaced from the session" >&2
    exit 1
fi
echo "  ok: an existing second factor is not replaced by setting up again"
tfa_login "${next_code}"
expect_tfa_login false "a code cannot be used twice"
# expect_no_tfa_session <label>: the second user's cookie jar has no backend session
expect_no_tfa_session() {
    tfa_page_get
    if grep -q 'data-status=' "${tfa_page}"; then
        echo "FAIL: $1" >&2
        exit 1
    fi
    echo "  ok: $1"
}
for tfa_alias in log_in login_; do
    : > "${tfa_jar}"
    curl -sS --max-time 60 -c "${tfa_jar}" -b "${tfa_jar}" -o "${tfa_response}" \
        --data-urlencode "username=${tfa_user}" --data-urlencode "password=${tfa_password}" "${base_url}/backend/Login/${tfa_alias}"
    expect_tfa_login false "login via another spelling of the action asks for the code (${tfa_alias})"
    expect_no_tfa_session "no backend session after login via ${tfa_alias}"
done
# A login that fails inside Shopware after the password check must not leave a session either.
: > "${tfa_jar}"
curl -sS --max-time 60 -c "${tfa_jar}" -b "${tfa_jar}" -o /dev/null \
    --data-urlencode "username=${tfa_user}" --data-urlencode "password=${tfa_password}" --data-urlencode "locale[sw5cs]=1" "${base_url}/backend/Login/login"
expect_no_tfa_session "no backend session after an interrupted login"

set_config backendTwoFactorEnabled false
apply_changes
tfa_login
expect_tfa_login true "module switched off: password alone"
if ! grep -q 'Backend login without code check' "${plugin_logs[@]}"; then
    echo "FAIL: login without code check while the module is off is not logged" >&2
    exit 1
fi
echo "  ok: login without code check is logged while the module is off"
tfa_check_output="$(mktemp)"
console sw5cs:security-check > "${tfa_check_output}" 2>&1 || true
if ! grep -qE '^ +WARNING +.*(Zwei-Faktor|two-factor)' "${tfa_check_output}"; then
    echo "FAIL: security check does not warn about the switched-off two-factor module" >&2
    cat "${tfa_check_output}" >&2
    exit 1
fi
echo "  ok: security check warns about the switched-off two-factor module"
set_config backendTwoFactorEnabled true
apply_changes

backend_login
fetch_admin_two_factor() {
    curl -sS --max-time 60 -c "${cookie_jar}" -b "${cookie_jar}" -o "${tfa_page}" "${base_url}/backend/Sw5csTwoFactor"
}
fetch_admin_two_factor
grep -q 'data-action="reset"' "${tfa_page}" || { echo "FAIL: administrator does not see users with two-factor login" >&2; exit 1; }
echo "  ok: administrator sees users with two-factor login"

# The reused code above already counted as a failure, so the lock may come before the fifth try here.
tfa_locked=""
for _ in 1 2 3 4 5; do
    tfa_login 000000
    if grep -q '"lockedUntil":"20' "${tfa_response}"; then
        tfa_locked="yes"
        break
    fi
done
[[ -n "${tfa_locked}" ]] || { echo "FAIL: account not locked after repeated wrong codes: $(head -c 300 "${tfa_response}")" >&2; exit 1; }
echo "  ok: account locked after repeated wrong codes"
tfa_lock_seconds="$(php "${script_dir}/../Tests/Integration/two-factor-lock.php" "${shopware_root}" "${tfa_user}")"
if [[ ! "${tfa_lock_seconds}" =~ ^[0-9]+$ ]] || (( tfa_lock_seconds <= 0 )); then
    echo "FAIL: the plugin did not store a lock (${tfa_lock_seconds})" >&2
    exit 1
fi
for _ in 1 2 3 4 5 6; do
    tfa_login 000000
done
tfa_lock_after="$(php "${script_dir}/../Tests/Integration/two-factor-lock.php" "${shopware_root}" "${tfa_user}")"
if (( tfa_lock_after + 5 < tfa_lock_seconds )); then
    echo "FAIL: further logins shortened the lock from ${tfa_lock_seconds} to ${tfa_lock_after} seconds" >&2
    exit 1
fi
echo "  ok: the plugin's lock holds against further login attempts"
if ! grep -q 'Backend account locked after repeated wrong two-factor codes' "${plugin_logs[@]}"; then
    echo "FAIL: lock is not logged" >&2
    exit 1
fi
echo "  ok: lock is logged"

admin_token="$(sed -n 's/.*name="__csrf_token" value="\([^"]*\)".*/\1/p' "${tfa_page}" | head -n 1)"
tfa_user_id="$(sed -n 's/.*<tr data-user="\([0-9]*\)">.*/\1/p' "${tfa_page}" | head -n 1)"
curl -sS --max-time 60 -c "${cookie_jar}" -b "${cookie_jar}" -o /dev/null \
    --data-urlencode "__csrf_token=${admin_token}" --data-urlencode "userId=${tfa_user_id}" "${base_url}/backend/Sw5csTwoFactor/reset"
fetch_admin_two_factor
if grep -q 'data-action="reset"' "${tfa_page}"; then
    echo "FAIL: administrator could not remove the two-factor login" >&2
    exit 1
fi
echo "  ok: administrator removes the two-factor login of another user"
if console sw5cs:two-factor:reset sw5cs-no-such-user > /dev/null 2>&1; then
    echo "FAIL: console reset of an unknown user must fail" >&2
    exit 1
fi
# Set up again, then remove it on the console (Shopware's own lock from the attempts above is lifted first).
php "${script_dir}/../Tests/Integration/two-factor-lock.php" "${shopware_root}" "${tfa_user}" unlock
tfa_login
expect_tfa_login true "login after the administrator removed the second factor"
tfa_page_get
tfa_page_post start
tfa_secret="$(sed -n 's/.*data-secret="\([^"]*\)".*/\1/p' "${tfa_page}" | head -n 1 | tr -d ' ')"
tfa_page_post confirm --data-urlencode "code=$(php "${script_dir}/../Tests/Integration/totp.php" "${tfa_secret}")"
grep -q 'data-status="enabled"' "${tfa_page}" || { echo "FAIL: second set-up failed" >&2; head -c 1500 "${tfa_page}" >&2; exit 1; }
tfa_login
expect_tfa_login false "password alone is rejected again"
console sw5cs:two-factor:reset "${tfa_user}" > /dev/null
tfa_login
expect_tfa_login true "console reset removes the second factor"

set_config backendPasswordPolicyEnabled true
apply_changes
backend_login
# update_tfa_password <password>: user administration, after password confirmation
update_tfa_password() {
    backend_post Login/validatePassword --data-urlencode "username=${SW_ADMIN_USER}" --data-urlencode "password=${SW_ADMIN_PASSWORD}"
    backend_post UserManager/updateUser --data-urlencode "id=${tfa_user_id}" --data-urlencode "username=${tfa_user}" --data-urlencode "password=$1"
}
update_tfa_password "ci-2fa-weak"
expect_guard_rejection "weak password is rejected"
update_tfa_password "Kaffee-Tasse-$(openssl rand -hex 4)-Q"
expect_backend_success "strong password is accepted"
set_config backendPasswordPolicyEnabled false
apply_changes
rm -f "${tfa_jar}" "${tfa_response}" "${tfa_page}"

echo "== 5i. Stored mail data is output as text in the backend"
backend_login
backend_app Mail view/main/info
expect_backend_app "mail template view is still delivered" "Shopware.apps.Mail.view.main.Info"
expect_backend_app "variable list encodes stored values" "Shopware.apps.Mail.view.main.Sw5csInfo"
backend_app MailLog view/list/mail_log
expect_backend_app "mail log list encodes subject and addresses" "Shopware.apps.MailLog.view.list.Sw5csMailLog"
backend_app MailLog view/detail/form_mixin
expect_backend_app "mail log details encode subject and addresses" "Shopware.apps.MailLog.view.detail.Sw5csFormMixin"

echo "== 5j. REST API restricted to allowed addresses"
api_key="$(php "${script_dir}/../Tests/Integration/api-key.php" "${shopware_root}" "${SW_ADMIN_USER}" set)"
expect_api_status() {
    local label="$1" expected="$2" status
    status="$(curl -sS --max-time 60 -o "${backend_response}" -w '%{http_code}' -u "${SW_ADMIN_USER}:${api_key}" "${base_url}/api/version")"
    if [[ "${status}" != "${expected}" ]]; then
        echo "FAIL: ${label}: expected HTTP ${expected}, got ${status}: $(head -c 300 "${backend_response}")" >&2
        exit 1
    fi
    echo "  ok: ${label} (HTTP ${status})"
}
expect_api_status "API is open without allowed addresses" 200
set_config apiAllowedAddresses "192.0.2.10, 2001:db8::/32"
apply_changes
expect_api_status "API rejects a client address that is not allowed" 403
if ! grep -q '"success":false' "${backend_response}"; then
    echo "FAIL: rejected API request did not return the API error response" >&2
    exit 1
fi
if ! grep -q 'REST API request from a client address that is not allowed was rejected' "${plugin_logs[@]}" \
    || grep -q '127\.0\.0\.1' "${plugin_logs[@]}"; then
    echo "FAIL: rejected API request not logged, or logged with the address" >&2
    exit 1
fi
echo "  ok: rejection is logged without the address"
set_config apiAllowedAddresses "192.0.2.10
127.0.0.0/8"
apply_changes
expect_api_status "API accepts an allowed client address" 200
set_config apiAllowedAddresses "127.0.0.300"
apply_changes
expect_api_status "invalid entries allow nothing" 403
set_config apiAllowedAddresses ""
apply_changes
expect_api_status "API is open again without allowed addresses" 200
php "${script_dir}/../Tests/Integration/api-key.php" "${shopware_root}" "${SW_ADMIN_USER}" remove > /dev/null

# Shopware answers saveTranslation with "success":null (the translation
# component returns nothing), so success is checked in the database.
expect_translation_saved() {
    local label="$1" expected="$2"
    if grep -q 'Community Security Guard' "${backend_response}" || grep -q '"success":false' "${backend_response}"; then
        echo "FAIL: ${label}: rejected: $(head -c 300 "${backend_response}")" >&2
        exit 1
    fi
    if ! php "${script_dir}/../Tests/Integration/content-guard.php" "${shopware_root}" fixture contains "${expected}"; then
        echo "FAIL: ${label}: translation not stored" >&2
        exit 1
    fi
    echo "  ok: ${label}"
}

echo "== 5k. Content check (editor content)"
content_scan_output="$(mktemp)"
if ! console sw5cs:content-guard:scan > "${content_scan_output}" 2>&1; then
    echo "FAIL: content scan reports findings in the fresh installation" >&2
    cat "${content_scan_output}" >&2
    exit 1
fi
echo "  ok: scan of the fresh installation finds nothing"
php "${script_dir}/../Tests/Integration/content-guard.php" "${shopware_root}" doctrine
backend_login
backend_post Translation/saveTranslation --data-urlencode "type=page" --data-urlencode "key=1" \
    --data-urlencode "language=9998" --data-urlencode 'data[html]=<p><a href="https://example.org/">sw5cs</a></p>'
expect_translation_saved "shop page translation with ordinary HTML is saved" 'https://example.org/'
backend_post Translation/saveTranslation --data-urlencode "type=page" --data-urlencode "key=1" \
    --data-urlencode "language=9998" --data-urlencode 'data[html]=<iframe src="javascript:sw5csMarker()"></iframe>'
expect_guard_rejection "shop page translation with a javascript: address is rejected"
curl -sS --max-time 60 -c "${cookie_jar}" -b "${cookie_jar}" -o "${backend_response}" -H "X-CSRF-Token: ${csrf_token}" "${base_url}/backend/Site?file=app"
expect_backend_app "shop pages module shows rejections when saving" "sw5csSiteSaveMessage"
curl -sS --max-time 60 -c "${cookie_jar}" -b "${cookie_jar}" -o "${backend_response}" "${base_url}/backend/"
expect_backend_app "backend editor removes script from loaded content" "sw5csEditorGuard"
expect_backend_app "backend views show stored values as text" "sw5csBackendOutput"
expect_backend_app "help texts of form fields are shown without script" "sw5csCleanHtml = clean"
expect_backend_app "grid cells without renderer are shown as text" "wrap(prototype, 'prepareData'"
api_key="$(php "${script_dir}/../Tests/Integration/api-key.php" "${shopware_root}" "${SW_ADMIN_USER}" set)"
api_status="$(curl -sS --max-time 60 -o "${backend_response}" -w '%{http_code}' -u "${SW_ADMIN_USER}:${api_key}" \
    -H 'Content-Type: application/json' -X POST \
    --data '{"parentId":3,"name":"sw5cs content check","cmsText":"<img src=\"sw5cs-marker.png\" onerror=\"sw5csMarker()\">"}' \
    "${base_url}/api/categories")"
if [[ "${api_status}" == 2* ]] || ! grep -q 'Community Security Guard' "${backend_response}"; then
    echo "FAIL: REST API: category with an event handler was not rejected (HTTP ${api_status}): $(head -c 300 "${backend_response}")" >&2
    exit 1
fi
echo "  ok: REST API rejects a category text with an event handler (HTTP ${api_status})"
expect_api_post() {
    local label="$1" path="$2" body="$3" expectation="$4" status
    status="$(curl -sS --max-time 60 -o "${backend_response}" -w '%{http_code}' -u "${SW_ADMIN_USER}:${api_key}" \
        -H 'Content-Type: application/json' -X POST --data "${body}" "${base_url}/api/${path}")"
    if [[ "${expectation}" == "rejected" ]]; then
        if [[ "${status}" != "400" ]] || ! grep -q 'Community Security Guard' "${backend_response}"; then
            echo "FAIL: ${label}: expected rejection (HTTP 400), got HTTP ${status}: $(head -c 300 "${backend_response}")" >&2
            exit 1
        fi
    elif [[ "${status}" != 2* ]] || grep -q 'Community Security Guard' "${backend_response}"; then
        echo "FAIL: ${label}: expected success, got HTTP ${status}: $(head -c 300 "${backend_response}")" >&2
        exit 1
    fi
    echo "  ok: ${label} (HTTP ${status})"
}
expect_api_post "REST API: translation with ordinary HTML is saved" translations \
    '{"key":1,"type":"page","shopId":1,"data":{"html":"<p><a href=\"https://example.org/\">sw5cs</a></p>"}}' saved
expect_api_post "REST API: translation with a javascript: address is rejected" translations \
    '{"key":1,"type":"page","shopId":1,"data":{"html":"<iframe src=\"javascript:sw5csMarker()\"></iframe>"}}' rejected
expect_api_post "REST API: category translation with an event handler is rejected" categories \
    '{"parentId":3,"name":"sw5cs translation","translations":{"1":{"shopId":1,"cmsText":"<img src=\"sw5cs.png\" onerror=\"sw5csMarker()\">"}}}' rejected
expect_api_post "REST API: translation with {fetch} is rejected by the template guard" translations \
    '{"key":1,"type":"documents","shopId":2,"data":{"1":{"Body_Value":"{fetch file=\"sw5cs-integration-marker.txt\"}"}}}' rejected
backend_post AttributeData/saveData --data-urlencode "_table=s_articles_attributes" --data-urlencode "_foreignKey=1" \
    --data-urlencode '__attribute_attr1=<img src="sw5cs.png" onerror="sw5csMarker()">'
expect_guard_rejection "free text field with an event handler is rejected"
backend_post ArticleList/createQueue --data-urlencode "resource=product" --data-urlencode "filterArray=[]" \
    --data-urlencode 'operations=[{"column":"Article.descriptionLong","operator":"set","value":"<img src=\"sw5cs.png\" onerror=\"sw5csMarker()\">"}]'
expect_guard_rejection "mass editing with an event handler is rejected"
php "${script_dir}/../Tests/Integration/api-key.php" "${shopware_root}" "${SW_ADMIN_USER}" remove > /dev/null
if ! grep -q 'Content check rejected editor content' "${plugin_logs[@]}" || grep -q 'sw5csMarker' "${plugin_logs[@]}"; then
    echo "FAIL: content check rejection not logged, or logged with content" >&2
    exit 1
fi
echo "  ok: rejections are logged without content"
php "${script_dir}/../Tests/Integration/content-guard.php" "${shopware_root}" fixture add
if console sw5cs:content-guard:scan > "${content_scan_output}" 2>&1; then
    echo "FAIL: content scan did not report the stored markers" >&2
    cat "${content_scan_output}" >&2
    exit 1
fi
# Source labels are snippets; the console uses the locale of the default shop.
if ! grep -qE 'Shopseite|Shop page' "${content_scan_output}" || ! grep -q 'event-handler' "${content_scan_output}" \
    || ! grep -qE 'Übersetzung|Translation' "${content_scan_output}" || ! grep -q 'script-url' "${content_scan_output}" \
    || grep -q 'sw5csMarker' "${content_scan_output}"; then
    echo "FAIL: content scan output does not name source and rule, or contains content" >&2
    cat "${content_scan_output}" >&2
    exit 1
fi
echo "  ok: scan reports stored markers with source and rule, without content"
php "${script_dir}/../Tests/Integration/content-guard.php" "${shopware_root}" fixture remove
set_config contentGuardEnabled false
apply_changes
backend_login
backend_post Translation/saveTranslation --data-urlencode "type=page" --data-urlencode "key=1" \
    --data-urlencode "language=9998" --data-urlencode 'data[html]=<iframe src="javascript:sw5csMarker()"></iframe>'
expect_translation_saved "switched-off content check does not interfere" 'sw5csMarker'
set_config contentGuardEnabled true
apply_changes
php "${script_dir}/../Tests/Integration/content-guard.php" "${shopware_root}" fixture remove
rm -f "${content_scan_output}"

echo "== 5l. Request hardening (storefront)"
search_page="$(mktemp)"
storefront_search() {
    curl -sS --max-time 60 -G -o "${search_page}" --data-urlencode "sSearch=$1" "${base_url}/search"
}
storefront_search 'sw5cs-harmless {M6}'
if ! grep -q 'sw5cs-harmless {M6}' "${search_page}"; then
    echo "FAIL: ordinary search term with braces was changed" >&2
    exit 1
fi
echo "  ok: ordinary input with braces is kept"
storefront_search 'sw5cs-request-marker {fetch file="sw5cs-marker.txt"}'
if grep -q 'sw5cs-request-marker' "${search_page}"; then
    echo "FAIL: search term with a Smarty construct reached the storefront" >&2
    exit 1
fi
echo "  ok: input with a Smarty construct is removed"
if ! grep -q 'Request hardening removed values from a storefront request' "${plugin_logs[@]}" \
    || grep -q 'sw5cs-request-marker' "${plugin_logs[@]}"; then
    echo "FAIL: request hardening not logged, or logged with the value" >&2
    exit 1
fi
echo "  ok: removal is logged without the value"
# Templates of other plugins read $_REQUEST via $smarty.request.
snippet_state="$(mktemp)"
php "${script_dir}/../Tests/Integration/request-snippet.php" "${shopware_root}" set "${snippet_state}" > /dev/null
apply_changes
storefront_search 'sw5cs-harmless {M6}'
if ! grep -qF 'sw5cs-request[sw5cs-harmless {M6}]' "${search_page}"; then
    echo "FAIL: \$smarty.request does not show an ordinary search term" >&2
    exit 1
fi
storefront_search 'sw5cs-request-marker {fetch file="sw5cs-marker.txt"}'
if ! grep -qF 'sw5cs-request[]' "${search_page}" || grep -q 'sw5cs-request-marker' "${search_page}"; then
    echo "FAIL: input with a Smarty construct reached \$smarty.request" >&2
    exit 1
fi
echo "  ok: input with a Smarty construct is removed from \$smarty.request"
curl -sS --max-time 60 -G -o "${search_page}" -H 'X-Sw5cs-Test: sw5cs-harmless {M6}' --data-urlencode "sSearch=sw5cs" "${base_url}/search"
if ! grep -qF 'sw5cs-server[sw5cs-harmless {M6}]' "${search_page}"; then
    echo "FAIL: \$smarty.server does not show an ordinary request header" >&2
    exit 1
fi
curl -sS --max-time 60 -G -o "${search_page}" -H 'X-Sw5cs-Test: sw5cs-header-marker {fetch file="sw5cs-marker.txt"}' --data-urlencode "sSearch=sw5cs" "${base_url}/search"
if ! grep -qF 'sw5cs-server[]' "${search_page}" || grep -q 'sw5cs-header-marker' "${search_page}"; then
    echo "FAIL: request header with a Smarty construct reached \$smarty.server" >&2
    exit 1
fi
if ! grep -q '"server.HTTP_X_SW5CS_TEST"' "${plugin_logs[@]}" || grep -q 'sw5cs-header-marker' "${plugin_logs[@]}"; then
    echo "FAIL: removed request header not logged, or logged with the value" >&2
    exit 1
fi
echo "  ok: request header with a Smarty construct is removed from \$smarty.server"
# Unencoded braces in the URL: the address is cleared like by Shopware's input filter, the page still works.
search_status="$(curl -sS -g --max-time 60 -o "${search_page}" -w '%{http_code}' "${base_url}/search?sSearch=sw5cs-uri-marker{fetch%20file=%22sw5cs-marker.txt%22}")"
if [[ "${search_status}" != "200" ]] || ! grep -qF 'sw5cs-request[]' "${search_page}" || grep -q 'sw5cs-uri-marker' "${search_page}"; then
    echo "FAIL: search with unencoded braces in the address: HTTP ${search_status}" >&2
    exit 1
fi
echo "  ok: address with unencoded braces still works"
php "${script_dir}/../Tests/Integration/request-snippet.php" "${shopware_root}" restore "${snippet_state}" > /dev/null
rm -f "${snippet_state}"
# Serialized PHP objects are cleared, serialized lists without objects are kept.
storefront_search 'a:1:{i:0;s:17:"sw5cs-list-marker";}'
if ! grep -q 'sw5cs-list-marker' "${search_page}"; then
    echo "FAIL: serialized list without objects was changed" >&2
    exit 1
fi
echo "  ok: serialized list without objects is kept"
storefront_search 'O:8:"stdClass":1:{s:1:"a";s:19:"sw5cs-object-marker";}'
if grep -q 'sw5cs-object-marker' "${search_page}"; then
    echo "FAIL: serialized object reached the storefront" >&2
    exit 1
fi
echo "  ok: serialized object is removed"
if ! grep -q 'serialized-object' "${plugin_logs[@]}" || grep -q 'sw5cs-object-marker' "${plugin_logs[@]}"; then
    echo "FAIL: removed object not logged, or logged with the value" >&2
    exit 1
fi
echo "  ok: removed object is logged without the value"
set_config requestGuardSerializedObjects false
apply_changes
storefront_search 'O:8:"stdClass":1:{s:1:"a";s:19:"sw5cs-object-marker";}'
if ! grep -q 'sw5cs-object-marker' "${search_page}"; then
    echo "FAIL: switched-off removal of objects still removes input" >&2
    exit 1
fi
storefront_search 'sw5cs-request-marker {fetch file="sw5cs-marker.txt"}'
if grep -q 'sw5cs-request-marker' "${search_page}"; then
    echo "FAIL: switch for objects also switched off the other rules" >&2
    exit 1
fi
echo "  ok: removal of objects can be switched off on its own"
set_config requestGuardSerializedObjects true
# Values are cleaned once more after the input filter.
apply_changes
storefront_search '&lt;b&gt;sw5cs-tag-marker&lt;/b&gt;'
if ! grep -q 'sw5cs-tag-marker' "${search_page}" || grep -qi '&lt;b&gt;sw5cs-tag-marker' "${search_page}"; then
    echo "FAIL: tag remains after the input filter, or the text was removed as well" >&2
    exit 1
fi
storefront_search 'sw5cs-size 5 < 10 > 3'
if ! grep -q 'sw5cs-size 5 &lt; 10 &gt; 3' "${search_page}"; then
    echo "FAIL: ordinary comparison signs were changed" >&2
    exit 1
fi
echo "  ok: tags are removed after the input filter, text is kept"
set_config requestGuardStripMarkup false
apply_changes
storefront_search '&lt;b&gt;sw5cs-tag-marker&lt;/b&gt;'
# Only makes a difference in Shopware 5.7.
if grep -q 'AntiXSS' "${shopware_root}/engine/Shopware/Plugins/Default/Frontend/InputFilter/Bootstrap.php" \
    && ! grep -qi '&lt;b&gt;sw5cs-tag-marker' "${search_page}"; then
    echo "FAIL: switched-off removal of tags still removes them" >&2
    exit 1
fi
echo "  ok: removal of tags can be switched off on its own"
set_config requestGuardStripMarkup true
apply_changes
# Identifiers in the checkout; the log shows whether a value was cleared.
checkout_request() {
    curl -sS --max-time 60 -G -o /dev/null --data-urlencode "$1=1" --data-urlencode "token=$2" "${base_url}/checkout/cart"
}
identifier_entries() {
    cat "${plugin_logs[@]}" 2> /dev/null | grep -c '"query.token":\["identifier"\]' || true
}
identifiers_before="$(identifier_entries)"
checkout_request expressCheckout 'EC-5AB12345_sw5cs'
checkout_request sw5csOther 'sw5cs"identifier'
if [ "$(identifier_entries)" != "${identifiers_before}" ]; then
    echo "FAIL: ordinary identifier or other request was changed" >&2
    exit 1
fi
checkout_request expressCheckout 'sw5cs"identifier'
if [ "$(identifier_entries)" -le "${identifiers_before}" ] || grep -q 'sw5cs"identifier\|sw5cs\\"identifier' "${plugin_logs[@]}"; then
    echo "FAIL: invalid identifier not cleared, or logged with the value" >&2
    exit 1
fi
echo "  ok: identifiers in the checkout are checked"
set_config requestGuardCheckoutValues false
apply_changes
identifiers_before="$(identifier_entries)"
checkout_request expressCheckout 'sw5cs"identifier'
if [ "$(identifier_entries)" != "${identifiers_before}" ]; then
    echo "FAIL: switched-off check of identifiers still clears values" >&2
    exit 1
fi
echo "  ok: check of identifiers can be switched off on its own"
set_config requestGuardCheckoutValues true
set_config requestGuardEnabled false
apply_changes
storefront_search 'sw5cs-request-marker {fetch file="sw5cs-marker.txt"}'
if ! grep -q 'sw5cs-request-marker' "${search_page}"; then
    echo "FAIL: switched-off request hardening still removes input" >&2
    exit 1
fi
echo "  ok: switched-off request hardening does not interfere"
set_config requestGuardEnabled true
apply_changes
rm -f "${search_page}"

echo "== 5m. Notepad and comparison only with POST or Ajax (storefront)"
# "compare/delete_all" and "note/add" without a product change nothing in the
# shop; the checks only look at the status. A POST without CSRF token is
# rejected by Shopware itself (not with 405), which is all the check needs.
method_status() {
    curl -sS --max-time 60 -o /dev/null -D "${raw_headers_file}" -w '%{http_code}' "$@"
}
expect_status() {
    local expected="$1" label="$2"
    shift 2
    local status
    status="$(method_status "$@")"
    if [[ "${status}" != "${expected}" ]]; then
        echo "FAIL: ${label}: expected HTTP ${expected}, got ${status}" >&2
        exit 1
    fi
    echo "  ok: ${label}: HTTP ${status}"
}
expect_status 200 "option off, GET compare/delete_all is not restricted" "${base_url}/compare/delete_all"
set_config storefrontPostOnlyEnabled true
apply_changes
# Also spellings that Shopware's dispatcher resolves to the same action.
for action in compare/delete_all compare/deleteAll compare/delete.all compare/delete_article/articleID/1 compare/add_article/articleID/1 note/add/ordernumber/sw5cs-marker note/a.dd/ordernumber/sw5cs-marker note/delete/sDelete/1; do
    expect_status 405 "option on, GET ${action%%/*}/${action#*/} is rejected" "${base_url}/${action}"
done
if ! grep -qi '^allow: POST' <(tr -d '\r' < "${raw_headers_file}"); then
    echo "FAIL: 405 response without 'Allow: POST'" >&2
    exit 1
fi
echo "  ok: 405 response has 'Allow: POST'"
expect_status 200 "option on, GET of the Ajax form (X-Requested-With) is allowed" -H 'X-Requested-With: XMLHttpRequest' "${base_url}/compare/delete_all"
expect_status 200 "option on, GET note/index (list) is allowed" "${base_url}/note"
status="$(method_status -X POST "${base_url}/compare/delete_all")"
if [[ "${status}" == "405" ]]; then
    echo "FAIL: option on, POST compare/delete_all was rejected with 405" >&2
    exit 1
fi
echo "  ok: option on, POST is not rejected by the plugin (HTTP ${status})"
if ! grep -q 'Storefront request with an unsuitable method' "${plugin_logs[@]}" \
    || grep -q 'sw5cs-marker' "${plugin_logs[@]}"; then
    echo "FAIL: rejection not logged, or logged with request data" >&2
    exit 1
fi
echo "  ok: rejection is logged without request data"
set_config storefrontPostOnlyEnabled false
apply_changes
expect_status 200 "option off again, GET compare/delete_all is not restricted" "${base_url}/compare/delete_all"

echo "== 5n. Page cache"
# Shopware's HTTP cache in debug mode (set in the test shop's config.php) names
# each request in "X-Symfony-Cache" with what it did: "store" (stored),
# "fresh" (served from the cache) or "miss" (not stored).
php "${script_dir}/../Tests/Integration/http-cache-plugin.php" "${shopware_root}" on
apply_changes
page="$(mktemp)"
jar_page_cache="$(mktemp)"
# cache_trace <curl arguments>: value of X-Symfony-Cache, body in ${page}
cache_trace() {
    curl -sS --max-time 60 -o "${page}" -D - "$@" | tr -d '\r' | grep -i '^x-symfony-cache: ' | cut -d' ' -f2- || true
}
# The header area shows the cart and account block of the visitor.
info_block='checkout[^;]*: [^;]*'
cache_trace "${base_url}/" > /dev/null
trace="$(cache_trace "${base_url}/")"
if [[ -z "${trace}" ]]; then
    echo "FAIL: no X-Symfony-Cache header, is the HTTP cache debug mode on?" >&2
    exit 1
fi
if ! grep -q 'GET /: fresh' <<< "${trace}" || ! grep -qE "${info_block}fresh" <<< "${trace}"; then
    echo "FAIL: guest page and its header block not served from the cache: ${trace}" >&2
    exit 1
fi
echo "  ok: guest page and its header block are served from the cache"
frontend_login "${jar_page_cache}"
expect_customer "${jar_page_cache}" logged-in "customer can log in with the HTTP cache"
cache_trace -b "${jar_page_cache}" -c "${jar_page_cache}" "${base_url}/" > /dev/null
trace="$(cache_trace -b "${jar_page_cache}" -c "${jar_page_cache}" "${base_url}/")"
if ! grep -qE "${info_block}" <<< "${trace}" || grep -qE "${info_block}(store|fresh)" <<< "${trace}"; then
    echo "FAIL: header block of the customer stored or served from the cache: ${trace}" >&2
    exit 1
fi
if ! grep -q 'Integration' "${page}"; then
    echo "FAIL: page of the customer does not show the customer's name" >&2
    exit 1
fi
echo "  ok: header block with the customer's name is not stored"
trace="$(cache_trace "${base_url}/")"
if ! grep -q 'GET /: fresh' <<< "${trace}" || grep -q 'Integration' "${page}"; then
    echo "FAIL: guest page after the customer's visit not from the cache or with the customer's name: ${trace}" >&2
    exit 1
fi
echo "  ok: guest page after the customer's visit comes from the cache, without the customer's name"
php "${script_dir}/../Tests/Integration/http-cache-plugin.php" "${shopware_root}" off
apply_changes
rm -f "${page}" "${jar_page_cache}" "${customer_page}"

echo "== 5o. REST API rights, links and codes, uploads, exports"
fixture="${script_dir}/../Tests/Integration/guard-fixture.php"
fixture_values="$(php "${fixture}" "${shopware_root}" add)"
eval "${fixture_values}"
admin_key="$(php "${script_dir}/../Tests/Integration/api-key.php" "${shopware_root}" "${SW_ADMIN_USER}" set)"

# expect_api <label> <status> <user> <key> <path> <curl args...>
expect_api() {
    local label="$1" expected="$2" user="$3" key="$4" path="$5" status
    shift 5
    status="$(curl -sS --max-time 60 -o "${backend_response}" -w '%{http_code}' -u "${user}:${key}" "$@" "${base_url}/api/${path}")"
    if [[ "${status}" != "${expected}" ]]; then
        echo "FAIL: ${label}: expected HTTP ${expected}, got ${status}: $(head -c 300 "${backend_response}")" >&2
        exit 1
    fi
    echo "  ok: ${label} (HTTP ${status})"
}

expect_api "role without rights cannot read addresses" 403 "${fixture_user}" "${fixture_key}" addresses
expect_api "role without rights cannot read payment methods" 403 "${fixture_user}" "${fixture_key}" paymentMethods
expect_api "role without rights cannot clear the cache" 403 "${fixture_user}" "${fixture_key}" caches/http -X DELETE
expect_api "countries stay readable" 200 "${fixture_user}" "${fixture_key}" "countries?limit=1"
expect_api "administrators can read addresses" 200 "${SW_ADMIN_USER}" "${admin_key}" addresses
expect_api "filter by login data is rejected" 400 "${SW_ADMIN_USER}" "${admin_key}" customers \
    -G --data-urlencode 'filter[0][property]=hashPassword' --data-urlencode 'filter[0][value]=x%'
expect_api "internal errors" 500 "${SW_ADMIN_USER}" "${admin_key}" customers \
    -G --data-urlencode 'filter[0][property]=sw5csUnknown' --data-urlencode 'filter[0][value]=1'
if grep -q 'sw5csUnknown' "${backend_response}"; then
    echo "FAIL: the answer contains the message of the internal error" >&2
    exit 1
fi
echo "  ok: internal errors are answered without details"
php "${script_dir}/../Tests/Integration/api-key.php" "${shopware_root}" "${SW_ADMIN_USER}" remove > /dev/null

# expect_code <code> <0|1> <label>: the newsletter page is opened with a confirmation code
expect_code() {
    curl -sS --max-time 60 -o /dev/null "${base_url}/newsletter?sConfirmation=$1"
    if [[ "$(php "${fixture}" "${shopware_root}" code "$1")" != "$2" ]]; then
        echo "FAIL: $3" >&2
        exit 1
    fi
    echo "  ok: $3"
}
expect_code sw5cs-fixture-password 1 "a code for another purpose is not used up"
expect_code sw5cs-fixture-newsletter 0 "a newsletter code is accepted"

# expect_size <empty|content> <path> <label>
expect_size() {
    local size state="empty"
    size="$(curl -sS --max-time 60 "${base_url}/$2" | tr -d '[:space:]' | wc -c | tr -d ' ')"
    if [[ "${size}" -gt 0 ]]; then
        state="content"
    fi
    if [[ "${state}" != "$1" ]]; then
        echo "FAIL: $3: expected $1, got ${size} characters" >&2
        exit 1
    fi
    echo "  ok: $3"
}
old_hash="$(php -r 'echo md5("1|" . $argv[1] . "|");' "${fixture_mailing}")"
old_preview_hash="$(php -r 'echo md5($argv[1] . "|");' "${fixture_mailing}")"
expect_size empty "backend/newsletter/view?campaign=${fixture_mailing}&mailaddress=1&hash=${old_hash}" "newsletter link without signature is rejected"
expect_size empty "backend/newsletter/view?id=${fixture_mailing}&hash=${old_preview_hash}" "newsletter preview without login is rejected"
signed_hash="$(php "${fixture}" "${shopware_root}" sign 1 "${fixture_mailing}")"
expect_size content "backend/newsletter/view?campaign=${fixture_mailing}&mailaddress=1&hash=${signed_hash}" "newsletter link with signature is shown"
expect_size empty "widgets/emotion/index?emotionId=${fixture_emotion_off}&controllerName=index" "inactive shopping world is not delivered"
expect_size content "widgets/emotion/index?emotionId=${fixture_emotion_on}&controllerName=index" "active shopping world is delivered"

# storefront_form <path> <curl args...>: new session, then the form (XHR requests skip the frontend CSRF check)
form_jar="$(mktemp)"
form_page="$(mktemp)"
storefront_form() {
    local path="$1"
    shift
    : > "${form_jar}"
    curl -sS --max-time 60 -c "${form_jar}" -b "${form_jar}" -o /dev/null "${base_url}/${path}"
    curl -sS --max-time 60 -c "${form_jar}" -b "${form_jar}" -o "${form_page}" -w '%{http_code}' -H 'X-Requested-With: XMLHttpRequest' "$@" "${base_url}/${path}"
}
for address in "${fixture_address}" "unknown-${fixture_address}"; do
    status="$(storefront_form newsletter --data-urlencode "newsletter=${address}" --data 'subscribeToNewsletter=-1')"
    if [[ "${status}" != "200" ]] || ! grep -qE 'Falls diese E-Mail-Adresse eingetragen war|If this email address was registered' "${form_page}"; then
        echo "FAIL: signing off from the newsletter gives another answer (HTTP ${status})" >&2
        exit 1
    fi
done
if [[ "$(php "${fixture}" "${shopware_root}" address)" != "0" ]]; then
    echo "FAIL: the address is still registered for the newsletter" >&2
    exit 1
fi
echo "  ok: signing off from the newsletter gives the same answer for known and unknown addresses"
for form in 'account/login|email[]=a&password[]=b' 'newsletter|newsletter[]=a&subscribeToNewsletter=-1' 'account/password|email[]=a'; do
    status="$(storefront_form "${form%%|*}" --data "${form#*|}")"
    if [[ "${status}" != "200" ]]; then
        echo "FAIL: ${form%%|*} with a list in a text field: expected HTTP 200, got ${status}" >&2
        exit 1
    fi
done
echo "  ok: lists in text fields of forms cause no error"
rm -f "${form_jar}" "${form_page}"

backend_login
printf '<svg xmlns="http://www.w3.org/2000/svg"><script>/* marker */</script></svg>' > "${upload_dir}/sw5cs-marker.svg"
backend_post "MediaManager/upload?albumID=-10" -F "fileId=@${upload_dir}/sw5cs-marker.svg;type=image/svg+xml"
expect_guard_rejection "SVG image with script is rejected"
backend_post Mail/verifySmarty --data-urlencode "id=${SW_TEST_MAIL_ID}" --data-urlencode 'value={config name=mailer_password}'
expect_guard_rejection "template with a secret setting is rejected"
curl -sS --max-time 60 -c "${cookie_jar}" -b "${cookie_jar}" -o "${backend_response}" -H "X-CSRF-Token: ${csrf_token}" \
    "${base_url}/backend/Analytics/getSearchTerms?format=csv&start=0&limit=100&fromDate=2020-01-01T00:00:00&toDate=2099-01-01T00:00:00"
if ! grep -qF "'=sw5cs-guard-fixture()" "${backend_response}"; then
    echo "FAIL: formula in the CSV export is not marked as text: $(head -c 300 "${backend_response}")" >&2
    exit 1
fi
echo "  ok: formula in the CSV export is marked as text"

echo "== 5p. Sources of files in the REST API, backend access, form fields, import of shopping worlds, number ranges"
admin_key="$(php "${script_dir}/../Tests/Integration/api-key.php" "${shopware_root}" "${SW_ADMIN_USER}" set)"

# expect_media <status> <address> <label>: a medium is created from the address and removed again
expect_media() {
    local body id
    body="$(php -r 'echo json_encode(["album" => -10, "description" => "sw5cs integration", "name" => "sw5cs-integration", "file" => $argv[1]]);' "$2")"
    expect_api "$3" "$1" "${SW_ADMIN_USER}" "${admin_key}" media -H 'Content-Type: application/json' -X POST --data "${body}"
    if [[ "$1" == "201" ]]; then
        id="$(php -r 'echo (int) (json_decode(file_get_contents($argv[1]), true)["data"]["id"] ?? 0);' "${backend_response}")"
        expect_api "test medium is removed" 200 "${SW_ADMIN_USER}" "${admin_key}" "media/${id}" -X DELETE
    fi
}
readonly GIF='R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'
mkdir "${upload_dir}/import"
php -r 'file_put_contents($argv[1], base64_decode($argv[2]));' "${upload_dir}/import/sw5cs.gif" "${GIF}"
expect_media 201 "data:image/gif;base64,${GIF}" "REST API: embedded image is accepted"
expect_media 400 "data:image/gif/x;base64,${GIF}" "REST API: embedded image with an unknown media type is rejected"
expect_media 400 "${upload_dir}/import/sw5cs.gif" "REST API: file of the server is rejected"
expect_media 400 "file://${upload_dir}/import/sw5cs.gif" "REST API: file address is rejected"
expect_media 400 "http://127.0.0.1:1/sw5cs.gif" "REST API: internal address is rejected"
expect_media 400 "ftp://127.0.0.1/sw5cs.gif" "REST API: FTP is rejected"
expect_api "REST API: download file with a blocked extension is rejected" 400 "${SW_ADMIN_USER}" "${admin_key}" articles \
    -H 'Content-Type: application/json' -X POST --data '{"name":"sw5cs","mainDetail":{"number":"sw5cs-esd","esd":{"file":"https://example.com/sw5cs.phar"}}}'
if ! grep -q 'type of the download file' "${backend_response}"; then
    echo "FAIL: the download file was not the reason: $(head -c 300 "${backend_response}")" >&2
    exit 1
fi

# storefront form: label and entries of a selection field
curl -sS --max-time 60 -o "${backend_response}" "${base_url}/forms/index/sFid/${fixture_form}"
if grep -qE '<(i|b)>sw5cs-(label|value)' "${backend_response}" || ! grep -q '&lt;i&gt;sw5cs-label&lt;/i&gt;' "${backend_response}" \
    || ! grep -q '<option>&lt;b&gt;sw5cs-value&lt;/b&gt;</option>' "${backend_response}"; then
    echo "FAIL: selection field of a form is not output as text" >&2
    exit 1
fi
echo "  ok: selection field of a form is output as text"

# expect_marker <yes|no> <marker> <label>
expect_marker() {
    local found="no"
    if grep -q -- "$2" "${backend_response}"; then
        found="yes"
    fi
    if [[ "${found}" != "$1" ]]; then
        echo "FAIL: $3: $(head -c 400 "${backend_response}")" >&2
        exit 1
    fi
    echo "  ok: $3"
}
backend_post Shipping/getShippingCosts --data "dispatchID=${fixture_dispatch}"
expect_marker yes sw5cs-sql-marker "administrators see own SQL conditions of shipping costs"
backend_post Mail/getMails --data "id=${fixture_mail}"
expect_marker yes sw5cs-customer-marker "administrators see the variables of the last mail"

# A plain link must not create a document, the preview stays possible.
document_status() {
    curl -sS --max-time 60 -c "${cookie_jar}" -b "${cookie_jar}" -o "${backend_response}" -w '%{http_code}' "$@"
}
status="$(document_status "${base_url}/backend/Order/createDocument?orderId=0&documentType=1")"
if [[ "${status}" == "200" ]] || grep -q '"success":true' "${backend_response}"; then
    echo "FAIL: document request without token was accepted (HTTP ${status})" >&2
    exit 1
fi
echo "  ok: document request without token is rejected (HTTP ${status})"
document_status "${base_url}/backend/Order/createDocument?orderId=0&documentType=1&preview=1" > /dev/null
expect_backend_success "document preview works without token"
backend_post Order/createDocument --data 'orderId=0&documentType=1'
expect_backend_success "document request with token is accepted"

# Links open documents as PDF, HTML needs the token.
# expect_document <path> <token> <type> <label>
expect_document() {
    local type
    type="$(curl -sS --max-time 60 -b "${cookie_jar}" -o "${backend_response}" -w '%{content_type}' -H "X-CSRF-Token: $2" \
        "${base_url}/backend/$1&preview=1&renderer=html&docComment=sw5cs-comment")"
    if [[ "${type}" != "$3"* ]]; then
        echo "FAIL: $4: got ${type}: $(head -c 300 "${backend_response}")" >&2
        exit 1
    fi
    echo "  ok: $4"
}
for path in "Document?id=${fixture_document}&typ=1" "Order/createDocument?orderId=${fixture_document}&documentType=1"; do
    expect_document "${path}" "" application/pdf "${path%%\?*}: link opens the PDF"
    expect_document "${path}" "${csrf_token}" text/html "${path%%\?*}: HTML with token"
done

backend_post Payment/updatePayments --data-urlencode "id=4" --data-urlencode "table=sw5cs marker"
expect_guard_rejection "payment method with an invalid table name is rejected"
backend_post ContentTypeManager/create -H 'Content-Type: application/json' \
    --data '{"name":"sw5cs","internalName":"sw5cs marker","fields":[{"name":"title","label":"Title","type":"text"}]}'
expect_guard_rejection "content type with an invalid name is rejected"
backend_post ContentTypeManager/create -H 'Content-Type: application/json' \
    --data '{"name":"sw5cs","internalName":"sw5csmarker","fields":[{"name":"title marker","label":"Title","type":"text"}]}'
expect_guard_rejection "content type with an invalid field name is rejected"
php "${fixture}" "${shopware_root}" customer-name
backend_post Partner/mapCustomerAccount --data "mapCustomerAccountValue=${fixture_customer}"
expect_marker yes '&lt;i&gt;sw5cs&lt;/i&gt;.*|[0-9]' "partner module: customer is output as text"
php "${fixture}" "${shopware_root}" customer-name-reset
php "${script_dir}/../Tests/Integration/input-checks.php" "${shopware_root}"

backend_post Log/getLogFileList
log_file="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["data"][0]["name"] ?? "";' "${backend_response}")"
fetch_with_login() {
    curl -sS --max-time 60 -b "${cookie_jar}" -o "${backend_response}" -D "${raw_headers_file}" "$1"
    tr -d '\r' < "${raw_headers_file}" | awk -F': ' 'NF >= 2 { printf "%s: %s\n", tolower($1), substr($0, length($1) + 3) }' > "${headers_file}"
}
fetch_with_login "${base_url}/backend/Log/downloadLogFile?logFile=${log_file}"
expect_header content-type "application/octet-stream"
expect_header cache-control "private, no-store"
if [[ "$(grep -c '^cache-control: ' "${headers_file}")" != "1" ]]; then
    echo "FAIL: cache-control is sent more than once" >&2
    exit 1
fi

fetch_with_login "${base_url}/backend/Systeminfo/info"
expect_marker yes 'PHP Version' "PHP info is shown"
expect_marker no 'Environment</h2>\|PHP Variables</h2>' "PHP info contains no environment and no request values"

# Snippet list: sorting only by its columns. Compared by namespace: rows with
# the same namespace have no fixed order.
snippet_list() {
    backend_post Snippet/getSnippets -G --data-urlencode 'filter=[]' --data-urlencode "sort=[{\"property\":\"$1\",\"direction\":\"$2\"}]" \
        -d start=0 -d limit=5 -d localeId=1 -d shopId=1
    php -r '$answer = json_decode(file_get_contents($argv[1]), true); echo empty($answer["success"]) ? "error" : json_encode(array_column($answer["data"], "namespace"));' "${backend_response}"
}
sorted_by_default="$(snippet_list 'sw5cs-unknown' ASC)"
sorted_by_name="$(snippet_list name DESC)"
if [[ "${sorted_by_default}" == "error" || "${sorted_by_name}" == "error" || "${sorted_by_default}" == "${sorted_by_name}" ]]; then
    echo "FAIL: snippet list is not sorted by its columns any more" >&2
    exit 1
fi
sorted_by_other="$(snippet_list 'length(name)' DESC)"
if [[ "${sorted_by_other}" != "${sorted_by_default}" ]]; then
    echo "FAIL: snippet list accepts other sorting: ${sorted_by_other} instead of ${sorted_by_default}" >&2
    exit 1
fi
echo "  ok: snippet list is only sorted by its columns"

php -r '
    foreach ([["large", 5001], ["small", 2]] as [$name, $files]) {
        $zip = new ZipArchive();
        $zip->open($argv[1] . "/sw5cs-" . $name . ".zip", ZipArchive::CREATE);
        for ($i = 0; $i < $files; ++$i) {
            $zip->addFromString("images/" . $i . ".txt", "");
        }
        $zip->close();
    }
' "${upload_dir}"
backend_post Emotion/upload -F "emotionfile=@${upload_dir}/sw5cs-large.zip;type=application/zip"
expect_guard_rejection "shopping world import with too many files is rejected"
backend_post Emotion/upload -F "emotionfile=@${upload_dir}/sw5cs-small.zip;type=application/zip"
expect_backend_success "small shopping world archive is accepted"
uploaded="$(php -r 'echo basename(json_decode(file_get_contents($argv[1]), true)["filePath"] ?? "");' "${backend_response}")"
if [[ -n "${uploaded}" ]]; then
    backend_post Emotion/afterImport --data "filePath=${uploaded}"
fi

# Number ranges: the form was opened with 500, then an order used the next number.
backend_app Config model/form/number
expect_marker yes sw5csLoadedNumber "form of the number ranges sends the number it was opened with"
# expect_number <number> <label>
expect_number() {
    local number
    number="$(php "${fixture}" "${shopware_root}" number)"
    if [[ "${number}" != "$1" ]]; then
        echo "FAIL: $2: expected number $1, got ${number}" >&2
        exit 1
    fi
    echo "  ok: $2"
}
# save_number <number> <opened with> <description>
save_number() {
    backend_post 'Config/saveValues?_repositoryClass=number' -H 'Content-Type: application/json' \
        --data "{\"id\":${fixture_number},\"name\":\"sw5cs-guard-fixture\",\"number\":\"$1\",\"sw5csLoadedNumber\":\"$2\",\"description\":\"$3\"}"
}
php "${fixture}" "${shopware_root}" increment
save_number 500 500 "Changed"
expect_backend_success "description of a number range is saved after an order"
expect_number 501 "number range keeps the number used by the order"
save_number 400 500 "Changed"
expect_guard_rejection "lower number is rejected if the form is out of date"
expect_number 501 "rejected number is not stored"
php "${fixture}" "${shopware_root}" increment
expect_number 502 "number range is not locked after a rejection"
save_number 400 502 "Changed"
expect_backend_success "lower number is saved on purpose"
expect_number 400 "number set on purpose is stored"
backend_post CanceledOrder/convertOrder --data "orderId=${fixture_order}"
expect_backend_success "canceled order is converted"
if [[ "$(php "${fixture}" "${shopware_root}" order)" != "1" ]]; then
    echo "FAIL: converted order has no valid order number" >&2
    exit 1
fi
echo "  ok: converted order got the next order number"

SW_ADMIN_USER="${fixture_reader}" SW_ADMIN_PASSWORD="${fixture_reader_password}" backend_login
backend_post Shipping/getShippingCosts --data "dispatchID=${fixture_dispatch}"
expect_backend_success "role with read rights sees shipping costs"
expect_marker no sw5cs-sql-marker "role without sql_rule does not see SQL conditions"
backend_post Mail/getMails --data "id=${fixture_mail}"
expect_backend_success "role with read rights sees mail templates"
expect_marker no sw5cs-customer-marker "role without customer rights does not see the data of the last mail"
expect_marker yes 'sUser.firstname' "names of the variables are still shown"
backend_post Mail/verifySmarty --data-urlencode "id=${fixture_mail}" --data-urlencode 'value={$sUser.firstname}'
expect_marker yes '\[firstname\]' "preview of a mail template uses example values"
backend_post Mail/getMailVariables --data-urlencode "mailId=${fixture_mail}" --data-urlencode 'prefix=' --data-urlencode 'smartyCode='
expect_marker no sw5cs-customer-marker "suggested variables contain no customer data"
backend_post Search/search --data-urlencode 'entity=Shopware\Models\Mail\Mail' --data-urlencode "id=${fixture_mail}"
expect_marker no sw5cs-customer-marker "entity search returns no customer data of mail templates"
backend_post Search/search --data-urlencode 'entity=Shopware\Models\Dispatch\Dispatch' --data-urlencode "id=${fixture_dispatch}"
expect_marker no sw5cs-sql-marker "entity search returns no SQL conditions"
# save_lists: voucher with a code and blog article with a comment
save_lists() {
    backend_post Voucher/saveVoucher -H 'Content-Type: application/json' --data '{"description":"sw5cs-guard-fixture","voucherCode":"","numberOfUnits":1,"value":1,"minimumCharge":0,"orderCode":"sw5cs-fixture","modus":1,"percental":0,"numOrder":1,"taxConfig":"default","strict":0,"shippingFree":0,"restrictArticles":"","Codes":[{"code":"sw5cs-guard-fixture"}]}'
    expect_backend_success "voucher is saved"
    backend_post Blog/saveBlogArticle -H 'Content-Type: application/json' --data '{"title":"sw5cs-guard-fixture","active":false,"categoryId":3,"displayDate":"01.01.2026","displayTime":"10:00","shortDescription":"","description":"","views":0,"template":"","tags":"","media":[],"assignedArticles":[],"shopIds":null,"comments":[{"name":"sw5cs-guard-fixture","headline":"x","comment":"x","active":false,"points":5,"eMail":"x@example.org","creationDate":"2026-01-01"}]}'
    expect_backend_success "blog article is saved"
}
save_lists
if [[ "$(php "${fixture}" "${shopware_root}" lists)" != "0" ]]; then
    echo "FAIL: role without the rights stored voucher codes or blog comments" >&2
    exit 1
fi
echo "  ok: voucher codes and blog comments need their own rights"

# save_article: product with a review
save_article() {
    backend_post Article/save -H 'Content-Type: application/json' --data '{"name":"sw5cs-guard-fixture","active":false,"taxId":1,"supplierName":"sw5cs-guard-fixture","supplierId":1,"lastStock":0,"mainDetail":[{"number":"sw5cs-fixture","active":false,"inStock":0}],"mainPrices":[],"votes":[{"name":"sw5cs-guard-fixture","headline":"x","comment":"x","points":5,"datum":"2026-01-01","active":true,"email":"x@example.org","answer":""}]}'
    expect_backend_success "product is saved"
}
save_article
fixture_articles="$(php "${fixture}" "${shopware_root}" article)"
if [[ "${fixture_articles}" != "1/0" ]]; then
    echo "FAIL: product with a review from a role without the right: expected 1/0, got ${fixture_articles}" >&2
    exit 1
fi
echo "  ok: reviews sent with a product need their own right"

# Login data of backend users is neither returned nor usable as a condition.
for search in 'Search/search --data-urlencode entity' 'EntitySearch/search --data-urlencode model'; do
    for model in User Customer; do
        # shellcheck disable=SC2086 # path and option are separate words
        backend_post ${search}="Shopware\\Models\\${model}\\${model}"
        expect_marker yes '"total":0[,}]' "${search%%/*}: ${model} needs the right for it"
        # shellcheck disable=SC2086
        backend_post ${search}="Shopware\\Models\\${model}\\${model}" --data-urlencode "ids=[${fixture_customer}]"
        expect_marker yes "\"data\":\[{\"id\":${fixture_customer},\"label\":\"#${fixture_customer}\",[^}]*}\],\"total\":1" "${search%%/*}: selected ${model} keeps its id"
        expect_marker no '"\(email\|username\|firstname\)"' "${search%%/*}: selected ${model} is shown without data"
    done
    # shellcheck disable=SC2086
    backend_post ${search}='Shopware\Models\Country\Country'
    expect_marker no '"total":0[,}]' "${search%%/*}: master data needs no right"
done
backend_post "Address/list?customerId=${fixture_customer}"
expect_marker yes 'Insufficient Permissions' "addresses need the right for customers"
backend_post Partner/mapCustomerAccount --data "mapCustomerAccountValue=${fixture_customer}"
expect_marker yes "^#${fixture_customer}|${fixture_customer}\$" "partner module: customers need the right for them"
backend_post 'CustomerQuickView/searchAssociation?association=orders'
expect_marker yes 'Insufficient Permissions' "records of customers need the right for customers"
backend_post Search/search --data-urlencode 'entity=Shopware\Models\Tax\Tax x, Shopware\Models\User\User'
expect_marker yes '"success":false' "entity search accepts only a class name"
backend_post Search/search --data-urlencode 'entity=Shopware\Models\Tax\Tax'
expect_backend_success "entity search still finds other records"
backend_post Base/getUsers
expect_backend_success "list of authors is still available"
expect_marker no '"\(password\|sessionId\)"' "list of authors contains no login data"
backend_post Base/getUsers -G --data-urlencode 'filter=[{"property":"password","value":"sw5cs-no-such-value"}]' --data-urlencode 'sort=[{"property":"sessionId","direction":"ASC"}]'
expect_marker yes "\"username\":\"${fixture_reader}\"" "list of authors cannot be filtered by login data"
backend_post Base/getUsers -G --data-urlencode "filter=[{\"property\":\"name\",\"value\":\"${fixture_reader}\"}]"
expect_marker yes '"total":1[,}]' "list of authors can still be filtered by name"

# Backend users are not reachable through the settings, other records are.
for action in getList getValues; do
    backend_post "Config/${action}?_repositoryClass=auth"
    expect_guard_rejection "settings do not read backend users (${action})"
    backend_post "Config/${action}?_repositoryClass=tax"
    expect_backend_success "settings still read other records (${action})"
done
backend_post Config/saveValues --data-urlencode "_repositoryClass=auth" --data-urlencode "id=${fixture_reader_id}" --data-urlencode "name=sw5cs-changed"
expect_guard_rejection "settings do not change backend users"
backend_post 'Config/saveValues?_repositoryClass=auth' -H 'Content-Type: application/json' --data "{\"id\":${fixture_reader_id},\"name\":\"sw5cs-changed\"}"
expect_guard_rejection "settings do not change backend users (JSON)"
backend_post Config/deleteValues --data-urlencode "_repositoryClass=auth" --data-urlencode "id=${fixture_reader_id}"
expect_guard_rejection "settings do not delete backend users"

php "${fixture}" "${shopware_root}" reader-name
SW_ADMIN_USER="${fixture_reader}" SW_ADMIN_PASSWORD="${fixture_reader_password}" backend_login
curl -sS --max-time 60 -c "${cookie_jar}" -b "${cookie_jar}" -o "${backend_response}" "${base_url}/backend/"
expect_marker yes "var userName = 'O.u0027Brien .u003Ci.u003Esw5cs" "backend start page: name of the user is output as text"
expect_marker yes "prototype, 'getLogoutSnippet'" "logout hint shows the name of the user as text"

# Administrators find the records, but no login data.
backend_login
for search in 'Search/search --data-urlencode entity' 'EntitySearch/search --data-urlencode model'; do
    # shellcheck disable=SC2086
    backend_post ${search}='Shopware\Models\User\User' --data-urlencode 'query=sw5cs-no-such-value'
    expect_marker yes "\"username\":\"${fixture_reader}\"" "${search%%/*}: term is not compared with login data"
    expect_marker no '"\(password\|encoder\|apiKey\|sessionId\)"' "${search%%/*}: no login data of backend users"
    # shellcheck disable=SC2086
    backend_post ${search}='Shopware\Models\Customer\Customer'
    expect_marker yes 'sw5cs-integration@example.com' "${search%%/*}: customers are found with the right for them"
    expect_marker no '"\(hashPassword\|encoder\|sessionId\)"' "${search%%/*}: no login data of customers"
done
backend_post EntitySearch/search -G --data-urlencode 'model=Shopware\Models\User\User' --data-urlencode 'filter=[{"property":"password","value":"sw5cs-no-such-value"}]'
expect_marker yes "\"username\":\"${fixture_reader}\"" "EntitySearch: login data is no condition"
backend_post "Address/list?customerId=${fixture_customer}"
expect_backend_success "addresses are shown with the right for customers"

if [[ "$(php "${fixture}" "${shopware_root}" mail)" != "1" ]]; then
    echo "FAIL: the stored variables of the mail template were changed" >&2
    exit 1
fi
echo "  ok: stored variables of the mail template are unchanged"

set_config apiMediaSources "${upload_dir}/import"
apply_changes
expect_media 201 "${upload_dir}/import/sw5cs.gif" "REST API: file of an allowed directory is accepted"
expect_media 400 "${upload_dir}/import/../sw5cs-small.zip" "REST API: path outside of the allowed directory is rejected"
set_config apiMediaSources ""
apply_changes
php "${script_dir}/../Tests/Integration/api-key.php" "${shopware_root}" "${SW_ADMIN_USER}" remove > /dev/null
php "${fixture}" "${shopware_root}" remove

echo "== 6. Template guard (Doctrine fallback)"
php "${script_dir}/../Tests/Integration/doctrine-template-guard.php" "${shopware_root}"

echo "== 6b. Scan of stored templates"
console sw5cs:template-guard:scan
echo "  ok: rejected templates were not stored"
php "${script_dir}/../Tests/Integration/scan-fixture.php" "${shopware_root}" add
scan_output="$(mktemp)"
if console sw5cs:template-guard:scan > "${scan_output}" 2>&1; then
    echo "FAIL: scan did not report the stored marker" >&2
    cat "${scan_output}" >&2
    exit 1
fi
if ! grep -q 'include-file' "${scan_output}" || ! grep -q 'Body_Value' "${scan_output}" \
    || ! grep -q 'static-class' "${scan_output}" || ! grep -q 'sw5cs/scan-fixture' "${scan_output}"; then
    echo "FAIL: scan output does not name field and rule" >&2
    cat "${scan_output}" >&2
    exit 1
fi
if grep -qi 'sw5csScanMarker' "${scan_output}"; then
    echo "FAIL: scan output contains template content" >&2
    exit 1
fi
echo "  ok: stored marker reported with field and rule, without content"
console sw5cs:template-guard:scan --relaxed > "${scan_output}" 2>&1 || true
if grep -q 'include-file' "${scan_output}" || ! grep -q 'static-class' "${scan_output}"; then
    echo "FAIL: --relaxed must skip only the {include}/{math} rules" >&2
    cat "${scan_output}" >&2
    exit 1
fi
echo "  ok: --relaxed skips the {include} rule but keeps the static class rule"
php "${script_dir}/../Tests/Integration/scan-fixture.php" "${shopware_root}" remove
rm -f "${scan_output}"

echo "== 7. Template guard can be switched off"
set_config templateGuardEnabled false
apply_changes
backend_login
backend_post Mail/verifySmarty --data-urlencode "id=${SW_TEST_MAIL_ID}" \
    --data-urlencode 'value={fetch file="sw5cs-integration-marker.txt"}'
if grep -q 'Community Security Guard' "${backend_response}"; then
    echo "FAIL: template guard still active although disabled" >&2
    exit 1
fi
echo "  ok: disabled template guard does not interfere"
set_config templateGuardEnabled true
apply_changes

echo "== 8. Deactivated plugin sends no headers and no longer hardens templates"
fetch "${base_url}/"
expect_header x-content-type-options "nosniff"
console sw:plugin:deactivate "${PLUGIN_NAME}"
apply_changes
fetch "${base_url}/"
expect_no_header x-content-type-options
backend_login
backend_app Mail view/main/info
if grep -qF "Shopware.apps.Mail.view.main.Sw5csInfo" "${backend_response}"; then
    echo "FAIL: deactivated plugin still extends the mail template view" >&2
    exit 1
fi
echo "  ok: mail template view is the original again"
php "${script_dir}/../Tests/Integration/javascript-escape.php" "${shopware_root}" legacy

echo "== 9. Uninstall"
console sw:plugin:uninstall "${PLUGIN_NAME}"
echo "  ok: plugin uninstalled"
php "${script_dir}/../Tests/Integration/acl-resource.php" "${shopware_root}" absent
php "${script_dir}/../Tests/Integration/table.php" "${shopware_root}" s_plugin_sw5cs_customer_login absent
php "${script_dir}/../Tests/Integration/table.php" "${shopware_root}" s_plugin_sw5cs_backend_two_factor absent
php "${script_dir}/../Tests/Integration/table.php" "${shopware_root}" s_plugin_sw5cs_secret absent

echo "All integration checks passed."
