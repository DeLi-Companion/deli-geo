#!/bin/bash
#
# Description: Points the Valhalla tiles link at a published build, recreates Valhalla and runs the smoke test; on failure switches back, smoke-tests the previous tiles and rejects the build.
#
# Usage: activate_tiles.sh BUILDS_DIRECTORY BUILD_ID
#
# Exit codes:
#   0  activated
#   1  activation failed; the previous tiles serve again and passed the smoke test
#   2  refused: usage, missing files or a rejected build (see status.sh); nothing was changed
#   3  activation failed; the previous tiles are unhealthy too, or there were none
#
# Every attempt is recorded in BUILDS_DIRECTORY/status.json. A build that fails the smoke test is rejected.
#
# Requirements:
#   - docker with the compose plugin, curl, jq, flock
#
# Variables (with defaults):
#   DELI_GEO_TILES_LINK         Symbolic link that Valhalla mounts at /data (required)
#   DELI_GEO_COMPOSE_FILE       Compose file that defines the Valhalla service (required)
#   DELI_GEO_VALHALLA_SERVICE   Name of the Valhalla service (default: valhalla)
#   DELI_GEO_SMOKE_REGIONS      Comma-separated regions whose smoke coordinates are used (default: berlin)
#   DELI_GEO_SMOKE_SCRIPT       Smoke test to run (default: the bundled smoke/smoke.sh)
#

set -euo pipefail
set -o errtrace
IFS=$'\n\t'

SCRIPT_DIRECTORY="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
readonly SCRIPT_DIRECTORY
# shellcheck source=common.sh
source "${SCRIPT_DIRECTORY}/common.sh"
trap 'log_error "Failed in ${BASH_SOURCE[0]} at line ${LINENO}"' ERR

DELI_GEO_VALHALLA_SERVICE="${DELI_GEO_VALHALLA_SERVICE:-valhalla}"
DELI_GEO_SMOKE_SCRIPT="${DELI_GEO_SMOKE_SCRIPT:-${SCRIPT_DIRECTORY}/../smoke/smoke.sh}"

point_link() {
    local target="$1"
    local temporary_link="${DELI_GEO_TILES_LINK}.new"
    ln -sfn "${target}" "${temporary_link}"
    mv -T "${temporary_link}" "${DELI_GEO_TILES_LINK}"
}

recreate_valhalla() {
    docker compose --file "${DELI_GEO_COMPOSE_FILE}" up --detach --force-recreate --wait "${DELI_GEO_VALHALLA_SERVICE}"
}

# A failure to write the status file is logged and never changes the outcome of the activation.
record_status() {
    "${SCRIPT_DIRECTORY}/status.sh" "$@" || log_error "Could not update status.json (status.sh $1)"
}

is_rejected() {
    "${SCRIPT_DIRECTORY}/status.sh" is-rejected "$1" "$2"
}

check_arguments() {
    : "${DELI_GEO_TILES_LINK:?DELI_GEO_TILES_LINK must be set}"
    : "${DELI_GEO_COMPOSE_FILE:?DELI_GEO_COMPOSE_FILE must be set}"
    require_command docker curl jq flock realpath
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

    if is_rejected "${builds_directory}" "${build_id}"; then
        log_error "Build ${build_id} is rejected; release it with status.sh release first"
        exit 2
    fi

    local started_at
    started_at="$(date --utc +%Y-%m-%dT%H:%M:%SZ)"
    local previous_target=""
    if [[ -L "${DELI_GEO_TILES_LINK}" ]]; then
        previous_target="$(readlink "${DELI_GEO_TILES_LINK}")"
    fi

    log_info "Activating tiles of build ${build_id}"
    point_link "${tiles_directory}"

    local rejection_reason="tile activation failed"
    if recreate_valhalla; then
        if "${DELI_GEO_SMOKE_SCRIPT}"; then
            log_info "Activated tiles of build ${build_id}"
            record_status record "${builds_directory}" activation "${build_id}" activated "${started_at}"
            return 0
        fi
        rejection_reason="tile smoke test failed"
    fi

    log_error "Activation of build ${build_id} failed: ${rejection_reason}"
    record_status reject "${builds_directory}" "${build_id}" "${rejection_reason}"

    if [[ -z "${previous_target}" ]]; then
        log_error "There were no previous tiles to switch back to"
        record_status record "${builds_directory}" activation "${build_id}" unhealthy "${started_at}"
        exit 3
    fi

    point_link "${previous_target}"
    if recreate_valhalla && "${DELI_GEO_SMOKE_SCRIPT}"; then
        log_info "Switched back to ${previous_target}"
        record_status record "${builds_directory}" activation "${build_id}" switched_back "${started_at}"
        exit 1
    fi

    log_error "The previous tiles ${previous_target} are unhealthy"
    record_status record "${builds_directory}" activation "${build_id}" unhealthy "${started_at}"
    exit 3
}

main "$@"
