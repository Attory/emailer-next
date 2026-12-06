#!/usr/bin/env bash
set -Eeuo pipefail
project_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
# Read the canonical stable release identity without booting the application.
target_version="$(awk '
    /^[[:space:]]*emailer[.]app_version[[:space:]]*:/ {
        count++
        if ($0 !~ /^[[:space:]]*emailer[.]app_version:[[:space:]]*\047(0|[1-9][0-9]*)[.](0|[1-9][0-9]*)[.](0|[1-9][0-9]*)\047[[:space:]]*$/) invalid = 1
        split($0, parts, "\047")
        version = parts[2]
    }
    END {
        if (count != 1 || invalid) exit 1
        print version
    }
' "$project_root/config/services.yaml")" || {
    printf 'Expected exactly one canonical emailer.app_version in config/services.yaml.\n' >&2
    exit 1
}
# Native maintenance packages accept their explicitly supported signed predecessors.
additional_maintenance_source=
case "$target_version" in
    1.3.13) maintenance_source=1.3.12; maintenance_commit=9c4a718eafabf287c2b9576990885bba838e2a8c ;;
    1.3.18) maintenance_source=1.3.17; maintenance_commit=c31ac1e0a6f739156dfa49998fc410cf0aea2c04 ;;
    1.3.17) maintenance_source=1.3.16; maintenance_commit=a94e761b5b4fe06cd808cf8a2bb9eed993198e21 ;;
    1.3.16) maintenance_source=1.3.14; maintenance_commit=27464d057ba2da49d993e6fa19aa5f0acaf6335d; additional_maintenance_source=1.3.15 ;;
    1.3.15) maintenance_source=1.3.14; maintenance_commit=27464d057ba2da49d993e6fa19aa5f0acaf6335d ;;
    1.3.14) maintenance_source=1.3.13; maintenance_commit=963c3050a0ac7c2fa022b761136cf65cc7c7abfb ;;
    *) maintenance_source=; maintenance_commit= ;;
esac
cd "$project_root"
app_image="${COMPOSE_PROJECT_NAME:-emailer-next}-app"
network="${COMPOSE_PROJECT_NAME:-emailer_next_ci}_edition"
state_root="$(mktemp -d /tmp/ripe106-ci-XXXXXX)"
chmod 0755 "$state_root"

rehearsal_failure() {
    local status="$1" line="$2" directory log
    trap - ERR
    printf 'Independent rehearsal failed: script line %s, status %s. Raw private logs are withheld.\n' "$line" "$status" >&2
    df -Pk "$state_root" >&2 || true
    df -Pi "$state_root" >&2 || true
    for directory in "$state_root"/light-*; do
        if [ ! -d "$directory" ] || [ -L "$directory" ]; then continue; fi
        if [ -f "$directory/rehearsal-phase" ] && [ ! -L "$directory/rehearsal-phase" ]; then
            printf 'Case %s phase: ' "$(basename "$directory")" >&2
            grep -Ex '(source-install|source-fixture|transition|legacy-clone-setup|legacy-clone-restore|legacy-clone-inspect|legacy-clone-execute|postaccept-smtp|native-backup|complete)' "$directory/rehearsal-phase" >&2 || true
        fi
        for log in "$directory/source-install.log" "$directory/recovery.log" "$directory/acceptance.log"; do
            if [ ! -f "$log" ] || [ -L "$log" ]; then continue; fi
            # Only fixed location/SQLSTATE captures: never dump an exception
            # message, query parameters, environment, key or credential value.
            sed -nE 's/.*In ([A-Za-z_][A-Za-z0-9_]*\.php) line ([0-9]+):.*/location=\1:\2/p; s/.*SQLSTATE\[([A-Z0-9]{5})\].*/sqlstate=\1/p' "$log" | sort -u | head -12 >&2 || true
        done
    done
    return "$status"
}
trap 'rehearsal_failure "$?" "$LINENO"' ERR
rehearse() {
    reset_rehearsal_mailboxes || return "$?"
    "$@" || return "$?"
    assert_no_rehearsal_actors || return "$?"
    check_rehearsal_mailboxes bounded || return "$?"
    # A converted-native outer case reuses its own Light tree internally.
    # Archive only when that WHOLE outer command, with every check, passed.
    docker run --rm --user root --network none -e EMAILER_ISOLATED_REHEARSAL=1 -e EMAILER_REHEARSAL_CASE_COMPLETED=1 \
        -v "$project_root:/tools:ro" -v "$state_root:/rehearsals" "$app_image" \
        bash /tools/tools/ci/compact-rehearsal-evidence.sh
}
if docker network inspect "$network" >/dev/null 2>&1; then
    printf 'Refusing an existing edition network.\n' >&2
    exit 1
fi
database_id="$(docker compose ps --quiet database)"
test -n "$database_id"
docker network create --internal "$network" >/dev/null
plain_mailpit="${network}_mailpit"
auth_mailpit="${network}_auth_mailpit"
source "$project_root/tools/ci/rehearsal-mailboxes.sh"
cleanup() {
    local status="$?"
    if [ "$status" = 0 ] && assert_no_rehearsal_actors \
        && mailbox_owned_or_absent "$plain_mailpit" && mailbox_owned_or_absent "$auth_mailpit"; then
        remove_rehearsal_mailbox "$plain_mailpit" || return 1
        remove_rehearsal_mailbox "$auth_mailpit" || return 1
        docker network disconnect "$network" "$database_id" >/dev/null || return 1
        docker network rm "$network" >/dev/null || return 1
    else
        printf 'Preserving isolated failed-case mailboxes and network for diagnosis.\n' >&2
        if [ "$status" = 0 ]; then status=1; fi
    fi
    return "$status"
}
trap cleanup EXIT
docker network connect --alias database "$network" "$database_id"
bash "$project_root/tools/ci/check-rehearsal-mailbox-isolation.sh" "$network" "$database_id" "$app_image"
# Compose's vendor volume is not visible in independent docker-run rehearsals.
docker run --rm --user root --network none -v "$project_root:/workspace" "$app_image" \
    sh -euc 'mkdir -p /workspace/vendor; cp -a /opt/emailer-vendor/. /workspace/vendor/'
# Older edition rehearsals consume the signed published Light fixture.
if [ -z "$maintenance_source" ]; then
mkdir "$state_root/published-light"
# Bound transient GitHub HTTP failures; persistent failures still stop before
# authenticated package verification, never substituting another source.
curl --fail --silent --show-error --location --retry 3 --retry-delay 2 --retry-max-time 60 https://github.com/Attory/emailer-light/releases/download/v1.0.0/emailer-light-1.0.0.zip --output "$state_root/published-light/emailer-light-1.0.0.zip"
curl --fail --silent --show-error --location --retry 3 --retry-delay 2 --retry-max-time 60 https://github.com/Attory/emailer-light/releases/download/v1.0.0/emailer-light-1.0.0-source.zip --output "$state_root/published-light/emailer-light-1.0.0-source.zip"
curl --fail --silent --show-error --location --retry 3 --retry-delay 2 --retry-max-time 60 https://raw.githubusercontent.com/Attory/emailer-light/b8705dc7ea8b42cea5af5ff89b4f8ed937da193a/release/emailer-light-release.pub --output "$state_root/published-light/emailer-light-release.pub"
printf '%s  %s\n' cfd9afb133c3bbfe7da6053aa2d121d325200c46f4db51e784699356d28d0e77 "$state_root/published-light/emailer-light-1.0.0.zip" 55932cc1f15f4d78553c00415c968eb1af976c49a088d2aaefcf7925d7dc43da "$state_root/published-light/emailer-light-1.0.0-source.zip" 1279a3202e656378c18b0b303c7605ebd9a2aadf3cc7de548306a0cdab42b6a8 "$state_root/published-light/emailer-light-release.pub" | sha256sum --check
fi
source_commit="$(git rev-parse HEAD)"
source_epoch="$(git show -s --format=%ct HEAD)"
supported_sources=${maintenance_source:-1.0.6,1.1.0,1.2.1,1.2.2,1.3.0,1.3.1,1.3.2,1.3.3,1.3.4,1.3.5}
if [ -n "$additional_maintenance_source" ]; then supported_sources="$supported_sources,$additional_maintenance_source"; fi
minimum_source=${maintenance_source:-1.0.6}
minimum_schema=20261015000000
target_schema=20261025000000
if [ "$target_version" = 1.3.14 ] || [ "$target_version" = 1.3.15 ] || [ "$target_version" = 1.3.16 ] || [ "$target_version" = 1.3.17 ]; then target_schema=20261206000000; fi
if [ "$target_version" = 1.3.18 ]; then target_schema=20261206100000; fi
historical_versions=(105 106 110 121 122 130 131 132 133 134 135)
if [ -n "$maintenance_source" ]; then
    minimum_schema=20261025000000
    if [ "$maintenance_source" = 1.3.14 ] || [ "$maintenance_source" = 1.3.16 ] || [ "$maintenance_source" = 1.3.17 ]; then minimum_schema=20261206000000; fi
    historical_versions=(105 106 maintenance)
    if [ -n "$additional_maintenance_source" ]; then historical_versions+=(maintenance-additional); fi
fi
# Runtime identities always match the source tree: never relabel HEAD as1.0.6.
docker run --rm --user root --network none -v "$project_root:/tools:ro" -v "$state_root:/rehearsals" "$app_image" bash -euc '
    mkdir -m0700 /rehearsals/test-keys
    mkdir -m0755 /rehearsals/target-package
    php /tools/tools/release/generate-test-keypair.php /rehearsals/test-keys/signing.key /rehearsals/target-package/ripe.pub
    php /tools/tools/release/build-package.php --artifact=/tools/build/artifact --output=/rehearsals/target-package --version="$3" --source="$1" --minimum-source="$4" --supported-sources="$5" --minimum-schema="$6" --schema="$7" --rollback-schema-compatible=false --signing-key=/rehearsals/test-keys/signing.key --source-date-epoch="$2" >/dev/null
' bash "$source_commit" "$source_epoch" "$target_version" "$minimum_source" "$supported_sources" "$minimum_schema" "$target_schema"
for version in "${historical_versions[@]}"; do
    historical_release="$maintenance_source"
    case "$version" in
        maintenance) historical_commit="$maintenance_commit" ;;
        maintenance-additional) historical_commit=b46c6251084f81f57694e728d893f538a446c89d; historical_release="$additional_maintenance_source" ;;
        105) historical_commit=3927f17d73190b9e99861a8e3b34b572226665a1 ;;
        106) historical_commit=e522f8ae007c4232b170f4717247378c4b897863 ;;
        110) historical_commit=171d6aa658e3aca77c60fb9c7803303d8f4788cd ;;
        121) historical_commit=adb8b71f913519da580b389e3a5a11c243dabbb4 ;;
        122) historical_commit=25e703c14b3f9ac6b864e3ad1f7e35b3cc2b74d8 ;;
        130) historical_commit=7d031aed9cfacaececef83498871330e664e1a62 ;;
        131) historical_commit=485999a788cb75277f8cc67a2ec811ad249c0614 ;;
        133) historical_commit=2b1526ec51e42cee0c87d0747ae9d204dafac939 ;;
        135) historical_commit=467b7b250475bf4715105f9ab59bec447b78c6e8 ;;
        134) historical_commit=0322393353e675437af490c4fbff3006b02e0702 ;;
        132) historical_commit=2a8603f460aa2326faa79c570b5e52782c3a1bb6 ;;
    esac
    mkdir -p "$state_root/source$version" "$state_root/native$version-package"
    if [[ "$version" == maintenance* ]]; then
        # The current runtime source footer derives from the real predecessor HEAD.
        git -C "$state_root/source$version" init --quiet
        git -C "$state_root/source$version" fetch --quiet --depth=1 "file://$project_root" "$historical_commit"
        git -C "$state_root/source$version" checkout --quiet --detach FETCH_HEAD
        test "$(git -C "$state_root/source$version" rev-parse HEAD)" = "$historical_commit"
    else
        git archive "$historical_commit" | tar -x -C "$state_root/source$version"
    fi
    # Release archives exclude tests. The historical rehearsal tools still need
    # their own exact fixture; never substitute today's fixture into old code.
    if [ "$version" != 105 ]; then
        mkdir -p "$state_root/source$version/tests/Fixtures"
        git show "$historical_commit:tests/Fixtures/upgrade-light-1.0.0.json" >"$state_root/source$version/tests/Fixtures/upgrade-light-1.0.0.json"
    fi
    # Connected preparation sees only historical public dependencies, no keys or runtime state.
    docker run --rm --user root --network bridge -v "$state_root/source$version:/source" "$app_image" bash -euc '
        cp -a /opt/emailer-vendor /source/vendor
        cp -a /app/assets/vendor /source/assets/vendor
        composer --working-dir=/source install --prefer-dist --no-scripts --no-interaction --no-progress
    '
    docker run --rm --user root --network none -v "$project_root:/tools:ro" -v "$state_root:/rehearsals" "$app_image" bash -euc '
        export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0="/rehearsals/source$1"
        bash "/rehearsals/source$1/tools/artifact/build.sh" >"/rehearsals/native$1-build.log" 2>&1 || { tail -n100 "/rehearsals/native$1-build.log"; exit 1; }
        if [[ "$1" == maintenance* ]]; then release="$4"; schema=20261025000000; if [ "$release" = 1.3.14 ] || [ "$release" = 1.3.15 ] || [ "$release" = 1.3.16 ] || [ "$release" = 1.3.17 ]; then schema=20261206000000; fi; elif [ "$1" = 105 ]; then release=1.0.5; schema=20261013000000; elif [ "$1" = 106 ]; then release=1.0.6; schema=20261015000000; elif [ "$1" = 110 ]; then release=1.1.0; schema=20261015000000; elif [ "$1" = 121 ]; then release=1.2.1; schema=20261015000000; elif [ "$1" = 122 ]; then release=1.2.2; schema=20261015000000; elif [ "$1" = 130 ]; then release=1.3.0; schema=20261015000000; elif [ "$1" = 131 ]; then release=1.3.1; schema=20261015000000; elif [ "$1" = 133 ]; then release=1.3.3; schema=20261025000000; elif [ "$1" = 135 ]; then release=1.3.5; schema=20261025000000; elif [ "$1" = 134 ]; then release=1.3.4; schema=20261025000000; else release=1.3.2; schema=20261015000000; fi
        php /tools/tools/release/build-package.php --artifact="/rehearsals/source$1/build/artifact" --output="/rehearsals/native$1-package" --version="$release" --source="$2" --minimum-source=1.0.5 --supported-sources=1.0.5 --minimum-schema=20261013000000 --schema="$schema" --rollback-schema-compatible=false --signing-key=/rehearsals/test-keys/signing.key --source-date-epoch="$3" >/dev/null
    ' bash "$version" "$historical_commit" "$source_epoch" "$historical_release"
    cp "$state_root/target-package/ripe.pub" "$state_root/native$version-package/ripe.pub"
done
export EMAILER_REHEARSAL_NETWORK="$network"
export EMAILER_REHEARSAL_APP_IMAGE="$app_image"
mkdir "$state_root/compaction-selfcheck"
docker run --rm --user root --network none \
    -v "$project_root:/tools:ro" -v "$state_root/compaction-selfcheck:/rehearsals" "$app_image" \
    bash /tools/tools/ci/check-rehearsal-compaction.sh
# Preserve complete historical failure/partial-DDL recovery coverage with the
# original reviewed1.0.6 code, tools and artifact. Test signatures are synthetic.
legacy="$state_root/source106/tools/upgrade"
legacy_target="$state_root/native106-package/emailer-next-1.0.6.zip"
legacy_key="$state_root/native106-package/ripe.pub"
rehearse bash "$legacy/run-native-update-rehearsal.sh" "$legacy_target" "$legacy_key" "$state_root/native105-package/emailer-next-1.0.5.zip" "$state_root" e522f8ae007c4232b170f4717247378c4b897863
rehearse env EMAILER_REHEARSAL_NATIVE_FAULT=1 bash "$legacy/run-native-update-rehearsal.sh" "$legacy_target" "$legacy_key" "$state_root/native105-package/emailer-next-1.0.5.zip" "$state_root" e522f8ae007c4232b170f4717247378c4b897863
for phase in journal preparing migrating; do
    rehearse env EMAILER_REHEARSAL_NATIVE_INTERRUPT="$phase" bash "$legacy/run-native-update-rehearsal.sh" "$legacy_target" "$legacy_key" "$state_root/native105-package/emailer-next-1.0.5.zip" "$state_root" e522f8ae007c4232b170f4717247378c4b897863
done
if [ -n "$maintenance_source" ]; then
    target="$state_root/target-package/emailer-next-$target_version.zip"
    key="$state_root/target-package/ripe.pub"
    predecessor="$state_root/nativemaintenance-package/emailer-next-$maintenance_source.zip"
    rehearse bash tools/upgrade/run-fresh-ripe-rehearsal.sh "$target" "$key" "$state_root" "$source_commit"
    rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE="$maintenance_source" bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$predecessor" "$state_root" "$source_commit"
    rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE="$maintenance_source" EMAILER_REHEARSAL_NATIVE_FAULT=1 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$predecessor" "$state_root" "$source_commit"
    for phase in journal preparing; do
        rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE="$maintenance_source" EMAILER_REHEARSAL_NATIVE_INTERRUPT="$phase" bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$predecessor" "$state_root" "$source_commit"
    done
    if [ -n "$additional_maintenance_source" ]; then
        predecessor="$state_root/nativemaintenance-additional-package/emailer-next-$additional_maintenance_source.zip"
        rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE="$additional_maintenance_source" bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$predecessor" "$state_root" "$source_commit"
        rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE="$additional_maintenance_source" EMAILER_REHEARSAL_NATIVE_FAULT=1 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$predecessor" "$state_root" "$source_commit"
    fi
    printf 'Historical recovery and the supported native maintenance update rehearsals passed.\n'
    exit 0
fi

# Current bounded nullable-column update: real process interruption before checkpoint,
# plus post-activation failure and full source-schema checkpoint recovery.
target="$state_root/target-package/emailer-next-$target_version.zip"
key="$state_root/target-package/ripe.pub"
rehearse bash tools/upgrade/run-fresh-ripe-rehearsal.sh "$target" "$key" "$state_root" "$source_commit"
rehearse bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$legacy_target" "$state_root" "$source_commit"
rehearse env EMAILER_REHEARSAL_NATIVE_FAULT=1 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$legacy_target" "$state_root" "$source_commit"
for phase in journal preparing; do
    rehearse env EMAILER_REHEARSAL_NATIVE_INTERRUPT="$phase" bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$legacy_target" "$state_root" "$source_commit"
done
for mode in success fault journal preparing; do
    case "$mode" in
        success) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.1.0 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native110-package/emailer-next-1.1.0.zip" "$state_root" "$source_commit" ;;
        fault) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.1.0 EMAILER_REHEARSAL_NATIVE_FAULT=1 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native110-package/emailer-next-1.1.0.zip" "$state_root" "$source_commit" ;;
        *) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.1.0 EMAILER_REHEARSAL_NATIVE_INTERRUPT="$mode" bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native110-package/emailer-next-1.1.0.zip" "$state_root" "$source_commit" ;;
    esac
done
for mode in success fault journal preparing; do
    case "$mode" in
        success) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.2.1 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native121-package/emailer-next-1.2.1.zip" "$state_root" "$source_commit" ;;
        fault) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.2.1 EMAILER_REHEARSAL_NATIVE_FAULT=1 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native121-package/emailer-next-1.2.1.zip" "$state_root" "$source_commit" ;;
        *) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.2.1 EMAILER_REHEARSAL_NATIVE_INTERRUPT="$mode" bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native121-package/emailer-next-1.2.1.zip" "$state_root" "$source_commit" ;;
    esac
done
for mode in success fault journal preparing; do
    case "$mode" in
        success) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.2.2 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native122-package/emailer-next-1.2.2.zip" "$state_root" "$source_commit" ;;
        fault) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.2.2 EMAILER_REHEARSAL_NATIVE_FAULT=1 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native122-package/emailer-next-1.2.2.zip" "$state_root" "$source_commit" ;;
        *) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.2.2 EMAILER_REHEARSAL_NATIVE_INTERRUPT="$mode" bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native122-package/emailer-next-1.2.2.zip" "$state_root" "$source_commit" ;;
    esac
done
for mode in success fault journal preparing; do
    case "$mode" in
        success) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.3.0 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native130-package/emailer-next-1.3.0.zip" "$state_root" "$source_commit" ;;
        fault) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.3.0 EMAILER_REHEARSAL_NATIVE_FAULT=1 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native130-package/emailer-next-1.3.0.zip" "$state_root" "$source_commit" ;;
        *) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.3.0 EMAILER_REHEARSAL_NATIVE_INTERRUPT="$mode" bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native130-package/emailer-next-1.3.0.zip" "$state_root" "$source_commit" ;;
    esac
done
for mode in success fault journal preparing; do
    case "$mode" in
        success) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.3.1 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native131-package/emailer-next-1.3.1.zip" "$state_root" "$source_commit" ;;
        fault) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.3.1 EMAILER_REHEARSAL_NATIVE_FAULT=1 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native131-package/emailer-next-1.3.1.zip" "$state_root" "$source_commit" ;;
        *) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.3.1 EMAILER_REHEARSAL_NATIVE_INTERRUPT="$mode" bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native131-package/emailer-next-1.3.1.zip" "$state_root" "$source_commit" ;;
    esac
done
for mode in success fault journal preparing migrating; do
    case "$mode" in
        success) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.3.2 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native132-package/emailer-next-1.3.2.zip" "$state_root" "$source_commit" ;;
        fault) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.3.2 EMAILER_REHEARSAL_NATIVE_FAULT=1 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native132-package/emailer-next-1.3.2.zip" "$state_root" "$source_commit" ;;
        *) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.3.2 EMAILER_REHEARSAL_NATIVE_INTERRUPT="$mode" bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native132-package/emailer-next-1.3.2.zip" "$state_root" "$source_commit" ;;
    esac
done
# Latest supported unchanged-schema native predecessors, including the actual
# published MFA/session repair base; no historical package is relabelled.
# Exercise a real DB-only source Pause after core commit, before native Finish.
rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE=1.3.4 EMAILER_REHEARSAL_NATIVE_POSTCORE_PAUSE=1 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native134-package/emailer-next-1.3.4.zip" "$state_root" "$source_commit"
for version in 1.3.3 1.3.4 1.3.5; do
    short="${version//./}"
    for mode in success fault journal preparing; do
        case "$mode" in
            success) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE="$version" bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native$short-package/emailer-next-$version.zip" "$state_root" "$source_commit" ;;
            fault) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE="$version" EMAILER_REHEARSAL_NATIVE_FAULT=1 bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native$short-package/emailer-next-$version.zip" "$state_root" "$source_commit" ;;
            *) rehearse env EMAILER_REHEARSAL_NATIVE_SOURCE="$version" EMAILER_REHEARSAL_NATIVE_INTERRUPT="$mode" bash tools/upgrade/run-native-update-rehearsal.sh "$target" "$key" "$state_root/native$short-package/emailer-next-$version.zip" "$state_root" "$source_commit" ;;
        esac
    done
done
# Light's production pin is never substituted to accommodate a CI signer.
# Publish the fully accepted Light release before enabling the corresponding
# private Ripe release: public release sidecars are authenticated by current code.
for light_version in 1.1.0 1.2.0 1.2.1 1.2.2 1.2.3 1.2.4 1.2.5 1.2.6 1.2.7 1.2.8 1.2.9 1.2.10 1.2.11 1.2.12; do
    for suffix in '' .manifest.json .sha256 .spdx.json .sig; do
        curl --fail --silent --show-error --location --retry 3 --retry-delay 2 --retry-max-time 60 "https://github.com/Attory/emailer-light/releases/download/v$light_version/emailer-light-$light_version.zip$suffix" --output "$state_root/published-light/emailer-light-$light_version.zip$suffix"
    done
done
for mode in success fault journal preparing migrating; do
    case "$mode" in
        success) rehearse bash tools/upgrade/run-converted-native-rehearsal.sh "$target" "$key" "$state_root/native110-package/emailer-next-1.1.0.zip" "$state_root/published-light/emailer-light-1.1.0.zip" "$state_root/published-light/emailer-light-release.pub" "$state_root" "$source_commit" "$state_root/source110" ;;
        fault) rehearse env EMAILER_REHEARSAL_NATIVE_FAULT=1 bash tools/upgrade/run-converted-native-rehearsal.sh "$target" "$key" "$state_root/native110-package/emailer-next-1.1.0.zip" "$state_root/published-light/emailer-light-1.1.0.zip" "$state_root/published-light/emailer-light-release.pub" "$state_root" "$source_commit" "$state_root/source110" ;;
        *) rehearse env EMAILER_REHEARSAL_NATIVE_INTERRUPT="$mode" bash tools/upgrade/run-converted-native-rehearsal.sh "$target" "$key" "$state_root/native110-package/emailer-next-1.1.0.zip" "$state_root/published-light/emailer-light-1.1.0.zip" "$state_root/published-light/emailer-light-release.pub" "$state_root" "$source_commit" "$state_root/source110" ;;
    esac
done
for light_version in 1.2.12 1.2.11 1.2.10 1.2.9 1.2.8 1.2.7 1.2.6 1.2.5 1.2.4 1.0.0 1.1.0 1.2.0 1.2.1 1.2.2 1.2.3; do
    printf 'Checking rich and minimal published Light %s fixtures.\n' "$light_version"
    rehearse env EMAILER_REHEARSAL_LIGHT_VERSION="$light_version" bash tools/upgrade/run-light-rehearsal.sh "$target" "$key" "$state_root/published-light/emailer-light-$light_version.zip" "$state_root/published-light/emailer-light-release.pub" "$state_root" "$source_commit"
    rehearse env EMAILER_REHEARSAL_LIGHT_VERSION="$light_version" EMAILER_REHEARSAL_MINIMAL=1 bash tools/upgrade/run-light-rehearsal.sh "$target" "$key" "$state_root/published-light/emailer-light-$light_version.zip" "$state_root/published-light/emailer-light-release.pub" "$state_root" "$source_commit"
done
printf 'Historical and current signed-package edition rehearsals passed on this PHP/MariaDB matrix member.\n'
