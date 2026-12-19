#!/bin/bash
#
# Description: Points the Valhalla tiles link at a published build, recreates Valhalla and runs the smoke test; on failure switches back, smoke-tests the previous tiles and rejects the build.
#
# Usage: activate_tiles.sh BUILDS_DIRECTORY BUILD_ID
#
# Exit codes:
#   0  activated
#   1  activation failed; the previous tiles serve again and passed the smoke test
#   2  refused or failed before the link was touched: usage, missing files, a rejected build or another activation running; nothing was changed
#   3  activation failed after the link was touched and the previous tiles are unhealthy too, or there were none (then the
#      link is removed and Valhalla stopped, as before the first activation); also any unexpected error after that point
#
# Every attempt is recorded in BUILDS_DIRECTORY/status.json. A build that fails the smoke test is rejected.
# Activating the build that already serves re-tests it: success is recorded as activated, failure as unhealthy (exit 3) without a rejection.
# Only one activation runs per builds directory (flock on BUILDS_DIRECTORY/.activation.lock).
#
# Requirements:
#   - docker with the compose plugin, curl, jq, flock
#   - status.sh and common.sh next to this script; smoke/smoke.sh and regions/*.smoke.json in the image's relative layout
#
# Variables (with defaults):
#   DELI_GEO_TILES_LINK         Symbolic link that Valhalla mounts at /data (required)
#   DELI_GEO_COMPOSE_FILE       Compose file that defines the Valhalla service (required)
#   DELI_GEO_VALHALLA_SERVICE   Name of the Valhalla service (default: valhalla)
#   DELI_GEO_SMOKE_REGIONS      Comma-separated regions whose smoke coordinates are used (default: the regions in the manifest of the build being tested)
#   DELI_GEO_SMOKE_SCRIPT       Smoke test to run (default: the bundled smoke/smoke.sh)
#

set -euo pipefail
set -o errtrace
IFS=$'\n\t'

SCRIPT_DIRECTORY="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
readonly SCRIPT_DIRECTORY
# shellcheck source=common.sh
source "${SCRIPT_DIRECTORY}/common.sh"
trap 'abort_on_unexpected_error "${LINENO}"' ERR

DELI_GEO_VALHALLA_SERVICE="${DELI_GEO_VALHALLA_SERVICE:-valhalla}"
DELI_GEO_SMOKE_SCRIPT="${DELI_GEO_SMOKE_SCRIPT:-${SCRIPT_DIRECTORY}/../smoke/smoke.sh}"

LINK_TOUCHED=false
BUILD_ID_IN_PROGRESS=""
STARTED_AT=""
BUILDS_DIRECTORY_IN_PROGRESS=""

# An unexpected error must not exit 1, which means "switched back, previous tiles healthy".
abort_on_unexpected_error() {
    log_error "Failed in ${BASH_SOURCE[0]} at line $1"
    trap - ERR
    if [[ "${LINK_TOUCHED}" != true ]]; then
        exit 2
    fi
    if [[ -n "${BUILD_ID_IN_PROGRESS}" ]]; then
        record_status record "${BUILDS_DIRECTORY_IN_PROGRESS}" activation "${BUILD_ID_IN_PROGRESS}" unhealthy "${STARTED_AT}"
    fi
    exit 3
}

point_link() {
    local target="$1"
    LINK_TOUCHED=true
    local temporary_link="${DELI_GEO_TILES_LINK}.new"
    ln -sfn "${target}" "${temporary_link}"
    mv -T "${temporary_link}" "${DELI_GEO_TILES_LINK}"
}

# A link left on a failed first build would make it look active, and the next activation would only re-test it.
remove_failed_first_tiles() {
    rm -f "${DELI_GEO_TILES_LINK}"
    docker compose --file "${DELI_GEO_COMPOSE_FILE}" stop "${DELI_GEO_VALHALLA_SERVICE}" || log_error "Could not stop Valhalla"
}

recreate_valhalla() {
    docker compose --file "${DELI_GEO_COMPOSE_FILE}" up --detach --force-recreate --wait "${DELI_GEO_VALHALLA_SERVICE}"
}

# A failure to write the status file is logged and never changes the outcome of the activation.
record_status() {
    "${SCRIPT_DIRECTORY}/status.sh" "$@" || log_error "Could not update status.json (status.sh $1)"
}

# Prints the regions to smoke-test for the tiles in the given valhalla directory: DELI_GEO_SMOKE_REGIONS, else the regions of the build's manifest, else nothing (smoke.sh then uses its default).
smoke_regions() {
    if [[ -n "${DELI_GEO_SMOKE_REGIONS:-}" ]]; then
        printf '%s\n' "${DELI_GEO_SMOKE_REGIONS}"
        return 0
    fi
    jq --raw-output '[.regions[].name] | join(",")' "$1/../manifest.json" 2>/dev/null || true
}

run_smoke_test() {
    local regions
    regions="$(smoke_regions "$1")"
    DELI_GEO_SMOKE_REGIONS="${regions}" "${DELI_GEO_SMOKE_SCRIPT}"
}

check_arguments() {
    : "${DELI_GEO_TILES_LINK:?DELI_GEO_TILES_LINK must be set}"
    : "${DELI_GEO_COMPOSE_FILE:?DELI_GEO_COMPOSE_FILE must be set}"
    require_command docker curl jq flock realpath
    if [[ ! -x "${SCRIPT_DIRECTORY}/status.sh" ]]; then
        log_error "Required script missing or not executable: ${SCRIPT_DIRECTORY}/status.sh"
        exit 1
    fi
    require_build_id "$2"
    local tiles_directory
    tiles_directory="$(realpath "$1")/$2/valhalla"
    require_file "${tiles_directory}/valhalla_tiles.tar"
    require_file "${tiles_directory}/valhalla.json"
}

main() {
    if [[ "${1:-}" == "--help" ]]; then
        show_help "${BASH_SOURCE[0]}"
        return 0
    fi

    if [[ $# -ne 2 ]]; then
        log_error "Usage: activate_tiles.sh BUILDS_DIRECTORY BUILD_ID"
        exit 2
    fi

    if ! (check_arguments "$@"); then
        exit 2
    fi

    local builds_directory build_id="$2"
    builds_directory="$(realpath "$1")"
    local tiles_directory="${builds_directory}/${build_id}/valhalla"

    local lock_descriptor
    if ! touch "${builds_directory}/.activation.lock"; then
        log_error "Cannot create ${builds_directory}/.activation.lock"
        exit 2
    fi
    exec {lock_descriptor}>"${builds_directory}/.activation.lock"
    if ! flock --nonblock "${lock_descriptor}"; then
        log_error "Another activation is running in ${builds_directory}"
        exit 2
    fi

    local rejection_status=0
    "${SCRIPT_DIRECTORY}/status.sh" is-rejected "${builds_directory}" "${build_id}" || rejection_status=$?
    case "${rejection_status}" in
        0) log_error "Build ${build_id} is rejected; release it with status.sh release first"; exit 2 ;;
        1) ;;
        *) log_error "Cannot read the rejection state of build ${build_id}"; exit 2 ;;
    esac

    STARTED_AT="$(date --utc +%Y-%m-%dT%H:%M:%SZ)"
    BUILD_ID_IN_PROGRESS="${build_id}"
    BUILDS_DIRECTORY_IN_PROGRESS="${builds_directory}"
    local started_at="${STARTED_AT}"
    local previous_target="" previous_directory=""
    if [[ -L "${DELI_GEO_TILES_LINK}" ]]; then
        previous_target="$(readlink "${DELI_GEO_TILES_LINK}")"
        previous_directory="$(realpath -m "${DELI_GEO_TILES_LINK}")"
    fi

    if [[ "${previous_directory}" == "$(realpath -m "${tiles_directory}")" ]]; then
        log_info "Build ${build_id} already serves; testing it again"
        if recreate_valhalla && run_smoke_test "${tiles_directory}"; then
            record_status record "${builds_directory}" activation "${build_id}" activated "${started_at}"
            return 0
        fi
        log_error "The serving build ${build_id} is unhealthy"
        record_status record "${builds_directory}" activation "${build_id}" unhealthy "${started_at}"
        exit 3
    fi

    log_info "Activating tiles of build ${build_id}"
    point_link "${tiles_directory}"

    local rejection_reason="tile activation failed"
    if recreate_valhalla; then
        if run_smoke_test "${tiles_directory}"; then
            log_info "Activated tiles of build ${build_id}"
            record_status record "${builds_directory}" activation "${build_id}" activated "${started_at}"
            return 0
        fi
        rejection_reason="tile smoke test failed"
    fi

    log_error "Activation of build ${build_id} failed: ${rejection_reason}"
    record_status reject "${builds_directory}" "${build_id}" "${rejection_reason}"

    if [[ -z "${previous_target}" ]]; then
        log_error "There were no previous tiles to switch back to; removing the link and stopping Valhalla"
        remove_failed_first_tiles
        record_status record "${builds_directory}" activation "${build_id}" unhealthy "${started_at}"
        exit 3
    fi

    point_link "${previous_target}"
    if recreate_valhalla && run_smoke_test "${previous_directory}"; then
        log_info "Switched back to ${previous_target}"
        record_status record "${builds_directory}" activation "${build_id}" switched_back "${started_at}"
        exit 1
    fi

    log_error "The previous tiles ${previous_target} are unhealthy"
    record_status record "${builds_directory}" activation "${build_id}" unhealthy "${started_at}"
    exit 3
}

main "$@"
