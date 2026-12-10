# OAuth example

A PAM Native app that signs in with `pushinbr/pam-native-auth-session` against a
minimal local OAuth 2.0 server, with PKCE (S256) and `state`. The plugin's device
tests drive the same pair.

```sh
# 1. The OAuth server, on the computer the emulator or simulator runs on.
IDP_STATE=/tmp/idp php -S 0.0.0.0:8765 examples/oauth/idp/index.php

# 2. The app.
cd examples/oauth/app
pam composer install
pam doctor --fix
pam dev            # or: pam build
```

Tap **Sign in**, then **Allow** on the server's page. The status line goes from
`Waiting for the provider` to `Signed in as dev@example.com`: the app checked the
`state`, and the server checked the PKCE verifier against the challenge before
issuing a token (`GET /exchanges` lists every check). **Deny** ends in
`Refused providerError access_denied`; closing the page ends in `Cancelled`; **Use
another app's scheme** ends in `InvalidArguments invalidScheme` without opening
anything.

The app reaches the server at `http://10.0.2.2:8765` on the Android emulator and
`http://127.0.0.1:8765` on the iOS simulator. Plain `http` is accepted only on
those loopback addresses; a real provider is `https`. The server in `idp/` is a
test double with one fixed account and no passwords: never deploy it.
