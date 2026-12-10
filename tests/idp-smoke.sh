#!/usr/bin/env bash
# shellcheck disable=SC2016 # the single-quoted strings are PHP code
# Smoke test of the example's OAuth server (examples/oauth/idp): the flow the
# device tests rely on, with curl. It checks that the server refuses a wrong
# PKCE verifier and a reused code, and answers a denial with access_denied.
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
port=${IDP_PORT:-18765}
state_dir=$(mktemp -d)
IDP_STATE=$state_dir php -S "127.0.0.1:$port" "$root/examples/oauth/idp/index.php" >"$state_dir/server.log" 2>&1 &
server=$!
trap 'kill "$server" 2>/dev/null || true; rm -rf "$state_dir"' EXIT
for _ in $(seq 50); do curl -s -o /dev/null "http://127.0.0.1:$port/exchanges" && break; sleep 0.1; done

base="http://127.0.0.1:$port"
redirect='dev.pam.examples.oauth:/oauth'
verifier=$(php -r 'echo rtrim(strtr(base64_encode(random_bytes(48)), "+/", "-_"), "=");')
challenge=$(php -r 'echo rtrim(strtr(base64_encode(hash("sha256", $argv[1], true)), "+/", "-_"), "=");' -- "$verifier")
query="response_type=code&client_id=pam-auth-session-example&redirect_uri=dev.pam.examples.oauth%3A%2Foauth&state=st1&code_challenge=$challenge&code_challenge_method=S256"
failures=0

expect() { # what, actual, expected
    if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1: expected $3, got $2"; failures=$((failures + 1)); fi
}
location() { curl -s -D - -o /dev/null -X POST --data "$query&decision=$1" "$base/authorize" | tr -d '\r' | sed -n 's/^location: //Ip'; }
code_of() { sed -E 's/.*[?&]code=([^&]*).*/\1/' <<<"$1"; }
token() { # code, verifier
    curl -s -o /dev/null -w '%{http_code}' -X POST \
        --data-urlencode grant_type=authorization_code --data-urlencode "code=$1" --data-urlencode "redirect_uri=$redirect" \
        --data-urlencode client_id=pam-auth-session-example --data-urlencode "code_verifier=$2" "$base/token"
}

expect 'the authorize page offers Allow' "$(curl -s "$base/authorize?$query" | grep -c 'id="allow"')" 1
expect 'plain PKCE is refused' "$(curl -s -o /dev/null -w '%{http_code}' "$base/authorize?${query/S256/plain}")" 400
expect 'an https redirect_uri is refused' "$(curl -s -o /dev/null -w '%{http_code}' "$base/authorize?${query/dev.pam.examples.oauth%3A%2Foauth/https%3A%2F%2Fevil.example}")" 400

allowed=$(location allow)
expect 'Allow redirects to the app scheme with the state' "$(grep -c '^dev.pam.examples.oauth:/oauth?code=.*&state=st1$' <<<"$allowed")" 1
expect 'a wrong verifier gets no token' "$(token "$(code_of "$allowed")" "x${verifier:1}")" 400
expect 'the code is single use, even after a failed exchange' "$(token "$(code_of "$allowed")" "$verifier")" 400

allowed=$(location allow)
expect 'the right verifier gets a token' "$(token "$(code_of "$allowed")" "$verifier")" 200
expect 'a reused code gets no token' "$(token "$(code_of "$allowed")" "$verifier")" 400
expect 'Deny redirects with access_denied and the state' "$(location deny)" "$redirect?error=access_denied&state=st1"
expect 'the exchange log has one success' "$(curl -s "$base/exchanges" | php -r '$e = json_decode(stream_get_contents(STDIN), true)["exchanges"]; echo count(array_filter($e, fn ($c) => !in_array(false, $c, true)));')" 1

[ "$failures" -eq 0 ] || exit 1
