#!/usr/bin/env bash
set -euo pipefail
if [ "$#" -ne 5 ]; then
    printf 'Usage: %s TARGET_ZIP TEST_PUBLIC_KEY VERIFIED_SOURCE_ZIP OUTPUT_DIR EXPECTED_COMMIT\n' "$0" >&2
    exit 2
fi
project_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
source "$project_root/tools/upgrade/rehearsal-target.sh"
archive="$(realpath "$1")"
public_key="$(realpath "$2")"
source_archive="$(realpath "$3")"
output_directory="$(realpath "$4")"
expected_commit="$5"
source_version="${EMAILER_REHEARSAL_NATIVE_SOURCE:-1.0.6}"
case "$source_version" in
    1.3.17) source_commit=c31ac1e0a6f739156dfa49998fc410cf0aea2c04 ;;
    1.3.16) source_commit=a94e761b5b4fe06cd808cf8a2bb9eed993198e21 ;;
    1.3.15) source_commit=b46c6251084f81f57694e728d893f538a446c89d ;;
    1.3.14) source_commit=27464d057ba2da49d993e6fa19aa5f0acaf6335d ;;
    1.3.13) source_commit=963c3050a0ac7c2fa022b761136cf65cc7c7abfb ;;
    1.3.12) source_commit=9c4a718eafabf287c2b9576990885bba838e2a8c ;;
    1.0.5) source_commit=3927f17d73190b9e99861a8e3b34b572226665a1 ;;
    1.3.5) source_commit=467b7b250475bf4715105f9ab59bec447b78c6e8 ;;
    1.3.4) source_commit=0322393353e675437af490c4fbff3006b02e0702 ;;
    1.3.3) source_commit=2b1526ec51e42cee0c87d0747ae9d204dafac939 ;;
    1.0.6) source_commit=e522f8ae007c4232b170f4717247378c4b897863 ;;
    1.1.0) source_commit=171d6aa658e3aca77c60fb9c7803303d8f4788cd ;;
    1.2.1) source_commit=adb8b71f913519da580b389e3a5a11c243dabbb4 ;;
    1.2.2) source_commit=25e703c14b3f9ac6b864e3ad1f7e35b3cc2b74d8 ;;
    1.3.0) source_commit=7d031aed9cfacaececef83498871330e664e1a62 ;;
    1.3.1) source_commit=485999a788cb75277f8cc67a2ec811ad249c0614 ;;
    1.3.2) source_commit=2a8603f460aa2326faa79c570b5e52782c3a1bb6 ;;
    *) printf 'Unsupported native rehearsal predecessor.\n' >&2; exit 2 ;;
esac
network="${EMAILER_REHEARSAL_NETWORK:?An internal disposable network is required}"
app_image="${EMAILER_REHEARSAL_APP_IMAGE:-emailer-next-app:latest}"
test "$(docker network inspect --format '{{.Internal}}' "$network")" = true
iteration="$(date +%s)_${RANDOM}"
case_root="$output_directory/ripe-update-$iteration"
source_name="$source_version"
converted=0
if [ -n "${EMAILER_REHEARSAL_NATIVE_CONVERTED_ROOT:-}" ]; then
    test "$source_version" = 1.1.0
    case_root="$(realpath "$EMAILER_REHEARSAL_NATIVE_CONVERTED_ROOT")"
    test "$(dirname "$case_root")" = "$output_directory"
    [[ "$(basename "$case_root")" =~ ^light-[0-9]+_[0-9]+$ ]]
    source_name=ripe-1.1.0
    converted=1
    log_root="$output_directory/converted-native-$iteration"
    mkdir -m0755 "$log_root"
else
    mkdir -m0755 "$case_root"
    log_root="$case_root"
fi
touch "$log_root/same-version.log" "$log_root/source-install.log" "$log_root/source-fixture.log" "$log_root/owner-enrollment.log" "$log_root/update.log" "$log_root/preservation.log"
run() {
    local options=()
    if [ -n "${rehearsal_detach:-}" ]; then options+=(--detach); fi
    if [ -n "${rehearsal_container:-}" ]; then options+=(--name "$rehearsal_container"); fi
    docker run --rm "${options[@]}" --user "${rehearsal_user:-root}" --network "$network" \
        -v "$project_root:/tools:ro" -v "$case_root:/rehearsal" \
        -v "$archive:/package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip:ro" \
        -v "$archive.manifest.json:/package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip.manifest.json:ro" \
        -v "$archive.sha256:/package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip.sha256:ro" \
        -v "$archive.spdx.json:/package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip.spdx.json:ro" \
        -v "$archive.sig:/package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip.sig:ro" \
        -v "$(dirname "$source_archive"):/native-source:ro" \
        -v "$public_key:/pinned-ripe.pub:ro" -v "$public_key:/package/ripe.pub:ro" \
        -e EMAILER_ISOLATED_REHEARSAL=1 \
        -e "EMAILER_REHEARSAL_TARGET_VERSION=$EMAILER_REHEARSAL_TARGET_VERSION" \
        -e EMAILER_REHEARSAL_NATIVE_TARGET=1 \
        -e "EMAILER_REHEARSAL_NATIVE_SOURCE=$source_version" \
        -e "EMAILER_REHEARSAL_NATIVE_POSTCORE_PAUSE=${EMAILER_REHEARSAL_NATIVE_POSTCORE_PAUSE:-0}" \
        -e "EMAILER_REHEARSAL_NATIVE_SOURCE_ROOT=$source_name" \
        -e "EMAILER_REHEARSAL_NATIVE_CONVERTED=$converted" \
        -e "MARIADB_SERVER_VERSION=${MARIADB_SERVER_VERSION:-10.11.19-MariaDB}" \
        "$app_image" "$@"
}
run php /tools/tools/release/verify-package.php --archive="/native-source/emailer-next-$source_version.zip" --public-key=/pinned-ripe.pub --current-version="$source_version" --expected-version="$source_version" --expected-source="$source_commit" --installed-source > "$log_root/preservation.log"
run php /tools/tools/release/verify-package.php --archive=/package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip --public-key=/pinned-ripe.pub --current-version="$source_version" --expected-version=${EMAILER_REHEARSAL_TARGET_VERSION} --expected-source="$expected_commit" >> "$log_root/preservation.log"
if [ "$converted" = 1 ]; then
    # The source was actually converted by the historical1.1 installer; do not
    # manufacture list contacts or replace its credentials/MFA/recovery keys.
    run bash -euc 'set -a; source /rehearsal/updater.env; set +a; php /tools/tools/upgrade/observe-native-update.php before; test ! -e /rehearsal/retained-conversion-target; mv /rehearsal/target /rehearsal/retained-conversion-target' >> "$log_root/preservation.log"
    # The historical conversion warmed a container against its older executable
    # at the same /rehearsal/target path. Retain that evidence, but give the new
    # executable a fresh writable cache; never reuse compiled source services.
    run bash -euc 'test -d /rehearsal/updater-runtime; test ! -e /rehearsal/retained-conversion-updater-runtime; mv /rehearsal/updater-runtime /rehearsal/retained-conversion-updater-runtime; mkdir -m0755 /rehearsal/updater-runtime'
else
run php /tools/tools/upgrade/prepare-ripe-rehearsal.php "ripe106_${iteration}_native" "/native-source/emailer-next-$source_version.zip" /pinned-ripe.pub "$source_version"
rehearsal_user=1000 run bash -euc 'set -a; source /rehearsal/runtime.env; set +a; php /rehearsal/source-releases/${EMAILER_REHEARSAL_NATIVE_SOURCE_ROOT}/bin/console emailer:setup:install --complete < /rehearsal/install-input' > "$log_root/source-install.log" 2>&1
run bash -euc 'set -a; source /rehearsal/runtime.env; export EMAILER_RUNTIME_DIR=/rehearsal/source-owner-runtime; set +a; php /tools/tools/upgrade/verify-owner-login.php "${EMAILER_REHEARSAL_NATIVE_SOURCE}"' > "$log_root/owner-enrollment.log" 2>&1
run bash -euc 'set -a; source /rehearsal/runtime.env; set +a; php /tools/tools/upgrade/seed-native-ripe105.php; chmod -R a-w /rehearsal/source-releases/${EMAILER_REHEARSAL_NATIVE_SOURCE_ROOT}' > "$log_root/source-fixture.log" 2>&1
rehearsal_user=1000 run bash -euc 'set -a; source /rehearsal/runtime.env; export EMAILER_RUNTIME_DIR=/rehearsal/source-owner-runtime; set +a; php /rehearsal/source-releases/${EMAILER_REHEARSAL_NATIVE_SOURCE_ROOT}/bin/console emailer:backup:create' >> "$log_root/source-fixture.log" 2>&1
run bash -euc 'set -a; source /rehearsal/runtime.env; set +a; php /tools/tools/upgrade/observe-native-update.php before' >> "$log_root/preservation.log"
rehearsal_user=1000 run bash -euc 'set -a; source /rehearsal/runtime.env; set +a; printf "%s\n%s\n" "Synthetic native recovery passphrase only" "Synthetic native recovery passphrase only" | php /rehearsal/source-releases/${EMAILER_REHEARSAL_NATIVE_SOURCE_ROOT}/bin/console emailer:secrets:export-recovery-key' >> "$log_root/source-fixture.log" 2>&1
fi
run php /tools/tools/upgrade/extract-rehearsal-target.php
if [ "$source_version" = 1.0.5 ] || [ "$source_version" = 1.3.3 ] || [ "$source_version" = 1.3.4 ] || [ "$source_version" = 1.3.5 ] || [ "$source_version" = 1.3.12 ] || [ "$source_version" = 1.3.13 ] || [ "$source_version" = 1.3.14 ] || [ "$source_version" = 1.3.15 ] || [ "$source_version" = 1.3.16 ] || [ "$source_version" = 1.3.17 ]; then
    run bash -euc 'set -a; source /rehearsal/updater.env; set +a; php /tools/tools/upgrade/prepare-native-production.php'
    if [ "$source_version" = 1.3.5 ]; then
        run bash -euc 'set -a; source /rehearsal/updater.env; set +a; php /tools/tools/upgrade/seed-published-control-footprint.php' >> "$log_root/preservation.log"
    fi
    # Policy/hold are intentional source fixture inputs, captured before update.
    run bash -euc 'set -a; source /rehearsal/updater.env; set +a; php /tools/tools/upgrade/observe-native-update.php before' >> "$log_root/preservation.log"
fi
# Converted cases retain historical acceptance files. Retire only completed
# harness synchronization markers before starting this independent fault test;
# stale ready/release markers must never masquerade as a newly held SQL lock.
run rm -f /rehearsal/fault-lock-ready /rehearsal/release-fault-lock /rehearsal/native-journal-only-observed /rehearsal/activation-fault-observed
verify_converted_functionality() {
    if [ "$converted" = 1 ]; then
        run bash -euc 'set -a; source /rehearsal/runtime.env; export EMAILER_RUNTIME_DIR=/rehearsal/native-post-acceptance-runtime; set +a; php /tools/tools/upgrade/verify-old-links.php; php /rehearsal/source-releases/${EMAILER_REHEARSAL_TARGET_VERSION}/bin/console emailer:delivery:resume; php /tools/tools/upgrade/verify-preserved-smtp.php; php /rehearsal/source-releases/${EMAILER_REHEARSAL_TARGET_VERSION}/bin/console emailer:delivery:quiesce' >> "$log_root/preservation.log" 2>&1
    fi
}
if [ -n "${EMAILER_REHEARSAL_NATIVE_INTERRUPT:-}" ]; then
    case "$EMAILER_REHEARSAL_NATIVE_INTERRUPT" in
        journal) fault_table=release_operation ;;
        preparing) fault_table=backup_record ;;
        migrating) fault_table=doctrine_migration_versions ;;
        *) printf 'Unsupported native interruption phase.\n' >&2; exit 2 ;;
    esac
    fault_lock="ripe106-native-lock-$iteration"
    fault_update="ripe106-native-update-$iteration"
    trap 'docker rm --force "$fault_update" "$fault_lock" >/dev/null 2>&1 || true' EXIT
    rehearsal_detach=1 rehearsal_container="$fault_lock" run bash -euc 'set -a; source /rehearsal/updater.env; set +a; php /tools/tools/upgrade/hold-rehearsal-table.php "$1"' bash "$fault_table" >/dev/null
    run bash -euc 'for iteration in {1..100}; do test ! -f /rehearsal/fault-lock-ready || exit 0; sleep 0.1; done; exit 1'
    rehearsal_detach=1 rehearsal_container="$fault_update" run bash -euc 'set -a; source /rehearsal/updater.env; export EMAILER_UPDATE_SOURCE_VERSION=${EMAILER_REHEARSAL_NATIVE_SOURCE}; set +a; printf "yes\n" | php /rehearsal/target/bin/console emailer:release:update /package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip --source-package=/native-source/emailer-next-${EMAILER_REHEARSAL_NATIVE_SOURCE}.zip' >/dev/null
    run bash -euc 'set -a; source /rehearsal/updater.env; set +a; php /tools/tools/upgrade/observe-native-interruption.php "$1"' bash "$EMAILER_REHEARSAL_NATIVE_INTERRUPT" >> "$log_root/preservation.log"
    docker kill "$fault_update" >/dev/null
    run php /tools/tools/upgrade/release-fault-lock.php
    for iteration in {1..100}; do
        if ! docker container inspect "$fault_lock" >/dev/null 2>&1; then break; fi
        sleep 0.1
    done
    if [ "$EMAILER_REHEARSAL_NATIVE_INTERRUPT" = migrating ]; then
        run rm /rehearsal/fault-lock-ready /rehearsal/release-fault-lock
        rehearsal_detach=1 rehearsal_container="$fault_lock" run bash -euc 'set -a; source /rehearsal/updater.env; set +a; php /tools/tools/upgrade/hold-rehearsal-table.php encrypted_secret' >/dev/null
        run bash -euc 'for iteration in {1..100}; do test ! -f /rehearsal/fault-lock-ready || exit 0; sleep 0.1; done; exit 1'
        rehearsal_detach=1 rehearsal_container="$fault_update" run bash -euc 'set -a; source /rehearsal/updater.env; export EMAILER_UPDATE_SOURCE_VERSION=${EMAILER_REHEARSAL_NATIVE_SOURCE}; set +a; operation=$(php /tools/tools/upgrade/observe-native-interruption.php operation); printf "yes\n" | php /rehearsal/target/bin/console emailer:release:update /package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip --source-package=/native-source/emailer-next-${EMAILER_REHEARSAL_NATIVE_SOURCE}.zip --recover-native-operation="$operation"' >/dev/null
        run bash -euc 'set -a; source /rehearsal/updater.env; set +a; php /tools/tools/upgrade/observe-native-interruption.php recovering' >> "$log_root/preservation.log"
        docker kill "$fault_update" >/dev/null
        run php /tools/tools/upgrade/release-fault-lock.php
        for iteration in {1..100}; do
            if ! docker container inspect "$fault_lock" >/dev/null 2>&1; then break; fi
            sleep 0.1
        done
    fi
    run bash -euc 'set -a; source /rehearsal/updater.env; export EMAILER_UPDATE_SOURCE_VERSION=${EMAILER_REHEARSAL_NATIVE_SOURCE}; set +a; operation=$(php /tools/tools/upgrade/observe-native-interruption.php operation); printf "yes\n" | php /rehearsal/target/bin/console emailer:release:update /package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip --source-package=/native-source/emailer-next-${EMAILER_REHEARSAL_NATIVE_SOURCE}.zip --recover-native-operation="$operation"; php /tools/tools/upgrade/observe-native-update.php restored; bash /tools/tools/upgrade/pause-recovered-native-source.sh; php /tools/tools/upgrade/lock-recovered-application.php native; printf "yes\n" | php /rehearsal/target/bin/console emailer:release:update /package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip --source-package=/native-source/emailer-next-${EMAILER_REHEARSAL_NATIVE_SOURCE}.zip --recover-native-operation="$operation"; php /tools/tools/upgrade/observe-native-update.php restored; printf "yes\n" | php /rehearsal/target/bin/console emailer:release:update /package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip --source-package=/native-source/emailer-next-${EMAILER_REHEARSAL_NATIVE_SOURCE}.zip; php /tools/tools/upgrade/observe-native-update.php after; if printf "yes\n" | php /rehearsal/target/bin/console emailer:release:update /package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip --source-package=/native-source/emailer-next-${EMAILER_REHEARSAL_NATIVE_SOURCE}.zip --recover-native-operation="$operation"; then exit 1; fi; php /tools/tools/upgrade/observe-native-update.php after' > "$log_root/update.log" 2>&1
    run bash /tools/tools/upgrade/finish-native-with-live-services.sh >> "$log_root/preservation.log" 2>&1
    verify_converted_functionality
    printf 'Actual native interruption, checked recovery and forward retry completed: %s\n' "$case_root"
    exit 0
fi
if [ "${EMAILER_REHEARSAL_NATIVE_FAULT:-0}" = 1 ]; then
    fault_watcher="ripe106-native-fault-$iteration"
    trap 'docker rm --force "$fault_watcher" >/dev/null 2>&1 || true' EXIT
    rehearsal_detach=1 rehearsal_container="$fault_watcher" run php /tools/tools/upgrade/fail-after-activation.php >/dev/null
    if run bash -euc 'set -a; source /rehearsal/updater.env; export EMAILER_UPDATE_SOURCE_VERSION=${EMAILER_REHEARSAL_NATIVE_SOURCE}; set +a; printf "yes\n" | php /rehearsal/target/bin/console emailer:release:update /package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip --source-package=/native-source/emailer-next-${EMAILER_REHEARSAL_NATIVE_SOURCE}.zip' > "$log_root/update.log" 2>&1; then
        printf 'Native post-activation fault unexpectedly passed.\n' >&2
        exit 1
    fi
    run test -f /rehearsal/activation-fault-observed
    run bash -euc 'set -a; source /rehearsal/updater.env; set +a; php /tools/tools/upgrade/observe-native-update.php restored' >> "$log_root/preservation.log"
    printf 'Actual native update post-activation recovery completed: %s\n' "$case_root"
    exit 0
fi
run bash -euc 'set -a; source /rehearsal/updater.env; export EMAILER_UPDATE_SOURCE_VERSION=${EMAILER_REHEARSAL_NATIVE_SOURCE}; set +a; printf "yes\n" | php /rehearsal/target/bin/console emailer:release:update /package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip --source-package=/native-source/emailer-next-${EMAILER_REHEARSAL_NATIVE_SOURCE}.zip; php /tools/tools/upgrade/observe-native-update.php after' > "$log_root/update.log" 2>&1
if run bash -euc 'set -a; source /rehearsal/updater.env; export EMAILER_UPDATE_SOURCE_VERSION=${EMAILER_REHEARSAL_NATIVE_SOURCE}; set +a; operation=$(php /tools/tools/upgrade/observe-native-interruption.php operation); printf "yes\n" | php /rehearsal/target/bin/console emailer:release:update /package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip --source-package=/native-source/emailer-next-${EMAILER_REHEARSAL_NATIVE_SOURCE}.zip --recover-native-operation="$operation"' >> "$log_root/update.log" 2>&1; then
    printf 'Completed native update permitted a recovery downgrade.\n' >&2
    exit 1
fi
run bash -euc 'set -a; source /rehearsal/updater.env; set +a; php /tools/tools/upgrade/observe-native-update.php after' >> "$log_root/preservation.log"
if [ "${EMAILER_REHEARSAL_NATIVE_POSTCORE_PAUSE:-0}" = 1 ]; then
    test "$source_version" = 1.3.4
    rehearsal_user=1000 run bash -euc 'set -a; source /rehearsal/runtime.env; set +a; php /rehearsal/source-releases/1.3.4/bin/console emailer:delivery:quiesce --no-interaction' >> "$log_root/preservation.log" 2>&1
fi
run bash /tools/tools/upgrade/finish-native-with-live-services.sh >> "$log_root/preservation.log" 2>&1
if [ "$EMAILER_REHEARSAL_TARGET_VERSION" = 1.3.16 ] || [ "$EMAILER_REHEARSAL_TARGET_VERSION" = 1.3.17 ] || [ "$EMAILER_REHEARSAL_TARGET_VERSION" = 1.3.18 ]; then
    # Metadata inspection intentionally allows verification of the current
    # signed package. The mutating updater must reject an authenticated replay.
    if run bash -euc '
        set -a
        source /rehearsal/updater.env
        export EMAILER_UPDATE_SOURCE_VERSION="$EMAILER_REHEARSAL_TARGET_VERSION"
        set +a
        archive="/package/emailer-next-${EMAILER_REHEARSAL_TARGET_VERSION}.zip"
        php /rehearsal/target/bin/console emailer:release:update "$archive" --source-package="$archive" --approved-target="$EMAILER_REHEARSAL_TARGET_VERSION" --no-interaction --no-ansi
    ' >"$log_root/same-version.log" 2>&1; then
        printf 'Updater accepted a same-version update.\n' >&2
        exit 1
    fi
    grep -Fq 'Release downgrade or same-version update is not allowed.' "$log_root/same-version.log"
fi
verify_converted_functionality
printf 'Actual native Ripe %s to %s update completed: %s\n' "$source_version" "$EMAILER_REHEARSAL_TARGET_VERSION" "$case_root"
