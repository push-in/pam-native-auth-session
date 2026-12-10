#!/usr/bin/env bash
# Runs inside reactivecircus/android-emulator-runner: installs the example app
# and the device test, then runs OAuthExampleDeviceTest against the example
# OAuth server the job started on the runner (10.0.2.2:8765 from the emulator).
set -euo pipefail

artifacts=${RUNNER_TEMP:?}/android-device
mkdir -p "$artifacts"
adb logcat -c || true

adb install -r -g "${EXAMPLE_APK:?}"
adb install -r -g android/build/outputs/apk/androidTest/debug/pam-native-auth-session-android-debug-androidTest.apk

# Chrome's first-run screens would cover the provider page in a fresh image.
adb shell 'echo "_ --disable-fre --no-default-browser-check --no-first-run" > /data/local/tmp/chrome-command-line'
adb shell am set-debug-app --persistent com.android.chrome || true
chrome=$(adb shell dumpsys package com.android.chrome | sed -n 's/^ *versionName=//p' | head -n 1 | tr -d '\r')
default_browser=$(adb shell cmd role get-role-holders android.app.role.BROWSER | tr -d '\r')
# Auth Tab needs Chrome 137+; an older Chrome exercises the Custom Tabs path.
echo "Chrome ${chrome:-not installed}, default browser ${default_browser:-none}: $( [ "${chrome%%.*}" -ge 137 ] 2>/dev/null && echo 'Auth Tab path' || echo 'Custom Tabs path')" \
  | tee -a "${GITHUB_STEP_SUMMARY:-/dev/null}"

set +e
adb shell am instrument -w -r \
  -e class dev.pam.authsession.OAuthExampleDeviceTest \
  -e idp http://10.0.2.2:8765 \
  dev.pam.authsession.test/androidx.test.runner.AndroidJUnitRunner | tee "$artifacts/instrumentation.txt"
set -e
adb logcat -d > "$artifacts/logcat.txt" || true
adb exec-out screencap -p > "$artifacts/last-screen.png" || true

grep -q '^OK (3 tests)' "$artifacts/instrumentation.txt" || { echo "::error::OAuthExampleDeviceTest did not pass"; exit 1; }
