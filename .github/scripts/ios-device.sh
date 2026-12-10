#!/usr/bin/env bash
# Criteria 1 to 3 on the iOS simulator, with PAM Native's installed-app UI
# driver (the PamNativeUITests scheme of the example's generated host, see
# pushinbr/pam-native docs/ios-ui-driver.md): sign in through
# ASWebAuthenticationSession against the example OAuth server on 127.0.0.1,
# cancel with the sheet's Cancel button, and refuse another app's scheme.
set -euo pipefail

app=${1:?the example app directory}
script=$(cd "$(dirname "$0")/../.." && pwd)/tests/ios-device-script.json
artifacts=${RUNNER_TEMP:?}/ios-device
mkdir -p "$artifacts/shots"

udid=$(xcrun simctl list devices available -j \
  | jq -r '[.devices | to_entries[] | select(.key | test("iOS-26")) | .value[] | select(.name | startswith("iPhone"))][0].udid')
[ -n "$udid" ] && [ "$udid" != null ] || { echo "::error::no iOS 26 iPhone simulator"; exit 1; }
xcrun simctl boot "$udid"
xcrun simctl bootstatus "$udid" -b

cd "$app/.pam-native/ios/App"
set +e
env TEST_RUNNER_PAM_UI_SCRIPT="$script" TEST_RUNNER_PAM_UI_SHOT_DIR="$artifacts/shots" \
  xcodebuild test -project PamNativeApp.xcodeproj -scheme PamNativeUITests \
    -destination "platform=iOS Simulator,id=$udid" \
    -parallel-testing-enabled NO -disable-concurrent-destination-testing \
    -resultBundlePath "$artifacts/ui.xcresult" CODE_SIGNING_ALLOWED=NO 2>&1 | tee "$artifacts/xcodebuild.log" | grep -E '^(Test Case|\*\* TEST|.*error:)'
status=${PIPESTATUS[0]}
set -e
xcrun simctl shutdown "$udid" || true
[ "$status" -eq 0 ] || { echo "::error::the iOS device flow failed (see the ios-device artifact)"; exit "$status"; }
