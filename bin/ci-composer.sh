#!/usr/bin/env bash
#
# This file is part of Sw5CommunitySecurity. (c) HQ GmbH, licensed under the
# GNU General Public License v3.0 (GPL-3.0-only), see LICENSE.
#
# Runs Composer and repeats the call after a pause if it fails, for the CI.
# Package downloads from GitHub are sometimes refused for a while
# (HTTP 429); a later attempt usually succeeds. A call that keeps failing
# fails the step after the last attempt.
#
# Usage: bin/ci-composer.sh <composer arguments>
#        CI_COMPOSER_ATTEMPTS and CI_COMPOSER_PAUSE (seconds, doubled after
#        each attempt) change the defaults of 3 attempts and 30 seconds.

set -uo pipefail

attempts="${CI_COMPOSER_ATTEMPTS:-3}"
pause="${CI_COMPOSER_PAUSE:-30}"

for attempt in $(seq 1 "${attempts}"); do
    status=0
    composer "$@" || status=$?
    if [[ "${status}" -eq 0 ]]; then
        exit 0
    fi
    if [[ "${attempt}" -eq "${attempts}" ]]; then
        echo "composer $*: failed after ${attempts} attempts" >&2
        exit "${status}"
    fi
    echo "composer $*: attempt ${attempt} of ${attempts} failed, next attempt in ${pause} seconds" >&2
    sleep "${pause}"
    pause=$((pause * 2))
done
