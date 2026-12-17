#!/bin/bash
#
# Description: Owns builds/status.json: build and activation attempts (newest last, newest 50 kept) and rejected build ids.
#
# Usage:
#   status.sh record BUILDS_DIRECTORY KIND BUILD_ID OUTCOME STARTED_AT [FAILED_STEP]
#       KIND build: OUTCOME published or failed; KIND activation: OUTCOME activated, switched_back, unhealthy or deferred
#       FAILED_STEP: a build step, or upload (written by a host wrapper); lower-case letters and underscores
#   status.sh reject BUILDS_DIRECTORY BUILD_ID REASON
#   status.sh release BUILDS_DIRECTORY BUILD_ID
#   status.sh is-rejected BUILDS_DIRECTORY BUILD_ID    exit 0 if rejected, 1 if not, 2 on any error
#
# Requirements:
#   - jq, flock
#
# A missing status file counts as empty; a corrupt one is kept as status.json.corrupt and replaced on the next write.
#

set -euo pipefail
set -o errtrace
IFS=$'\n\t'

SCRIPT_DIRECTORY="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
readonly SCRIPT_DIRECTORY
readonly ATTEMPTS_TO_KEEP=50
ERROR_EXIT_STATUS=1
readonly EMPTY_STATUS='{"attempts": [], "rejected_build_ids": []}'
# shellcheck source=common.sh
source "${SCRIPT_DIRECTORY}/common.sh"
trap 'log_error "Failed in ${BASH_SOURCE[0]} at line ${LINENO}"' ERR

is_valid_status() {
    jq --exit-status '(.attempts | type == "array") and (.rejected_build_ids | type == "array")' "$1" >/dev/null 2>&1
}

# Prints the current status; an absent or corrupt file reads as empty.
read_status() {
    local status_file="$1/status.json"
    if [[ -f "${status_file}" ]] && is_valid_status "${status_file}"; then
        cat "${status_file}"
    else
        printf '%s\n' "${EMPTY_STATUS}"
    fi
}

# Applies a jq filter to the status under an exclusive lock and replaces the file atomically.
# Arguments after the filter are passed to jq.
update_status() {
    local builds_directory="$1"
    local filter="$2"
    shift 2

    mkdir -p "${builds_directory}"
    local lock_descriptor
    exec {lock_descriptor}>"${builds_directory}/.status.lock"
    flock "${lock_descriptor}"

    local status_file="${builds_directory}/status.json"
    if [[ -f "${status_file}" ]] && ! is_valid_status "${status_file}"; then
        log_error "Corrupt ${status_file}; keeping it as status.json.corrupt and starting over"
        mv -f "${status_file}" "${status_file}.corrupt"
    fi

    local temporary_file
    temporary_file="$(mktemp "${builds_directory}/.status.json.XXXXXX")"
    if read_status "${builds_directory}" | jq "$@" "${filter}" > "${temporary_file}"; then
        chmod 0644 "${temporary_file}"
        mv -f "${temporary_file}" "${status_file}"
    else
        rm -f "${temporary_file}"
        return 1
    fi
}

require_choice() {
    local description="$1"
    local value="$2"
    shift 2
    local allowed
    for allowed in "$@"; do
        if [[ "${value}" == "${allowed}" ]]; then
            return 0
        fi
    done
    log_error "Invalid ${description}: ${value}"
    exit 1
}

record_attempt() {
    local builds_directory="$1"
    local kind="$2"
    local build_id="$3"
    local outcome="$4"
    local started_at="$5"
    local failed_step="${6:-}"

    require_build_id "${build_id}"
    case "${kind}" in
        build) require_choice "outcome of a build" "${outcome}" published failed ;;
        activation) require_choice "outcome of an activation" "${outcome}" activated switched_back unhealthy deferred ;;
        *) log_error "Invalid kind: ${kind}"; exit 1 ;;
    esac
    if [[ ! "${started_at}" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$ ]]; then
        log_error "Invalid started_at, expected YYYY-MM-DDTHH:MM:SSZ: ${started_at}"
        exit 1
    fi

    if [[ -n "${failed_step}" && ! "${failed_step}" =~ ^[a-z_]+$ ]]; then
        log_error "Invalid failed_step, expected lower-case letters and underscores: ${failed_step}"
        exit 1
    fi

    # A published build id is no longer rejected: the rejection belonged to an earlier build under the same id.
    # shellcheck disable=SC2016 # $names are jq variables
    update_status "${builds_directory}" '
        (if $kind == "build" and $outcome == "published" then .rejected_build_ids |= map(select(. != $build_id)) else . end)
        | .attempts |= ((. + [{
            kind: $kind,
            build_id: $build_id,
            outcome: $outcome,
            started_at: $started_at,
            finished_at: $finished_at,
            failed_step: (if $failed_step == "" then null else $failed_step end),
            reason: null
        }]) | .[-($keep | tonumber):])
    ' \
        --arg kind "${kind}" --arg build_id "${build_id}" --arg outcome "${outcome}" \
        --arg started_at "${started_at}" --arg finished_at "$(date --utc +%Y-%m-%dT%H:%M:%SZ)" \
        --arg failed_step "${failed_step}" --arg keep "${ATTEMPTS_TO_KEEP}"
}

# Appends a rejection attempt and adds or removes the build id; the reason is empty for a release.
change_rejection() {
    local builds_directory="$1"
    local build_id="$2"
    local outcome="$3"
    local reason="${4:-}"

    require_build_id "${build_id}"
    # shellcheck disable=SC2016 # $names are jq variables
    update_status "${builds_directory}" '
        .rejected_build_ids |= (map(select(. != $build_id)) + (if $outcome == "rejected" then [$build_id] else [] end))
        | .attempts |= ((. + [{
            kind: "rejection",
            build_id: $build_id,
            outcome: $outcome,
            started_at: $now,
            finished_at: $now,
            failed_step: null,
            reason: (if $reason == "" then null else $reason end)
        }]) | .[-($keep | tonumber):])
    ' \
        --arg build_id "${build_id}" --arg outcome "${outcome}" --arg reason "${reason}" \
        --arg now "$(date --utc +%Y-%m-%dT%H:%M:%SZ)" --arg keep "${ATTEMPTS_TO_KEEP}"
}

# Returns 0 if rejected, 1 if not, 2 if jq or the status file could not answer.
is_rejected() {
    local builds_directory="$1"
    local build_id="$2"
    local pipeline_status=0
    read_status "${builds_directory}" | jq --exit-status --arg build_id "${build_id}" '.rejected_build_ids | index($build_id) != null' >/dev/null || pipeline_status=$?
    case "${pipeline_status}" in
        0 | 1) return "${pipeline_status}" ;;
        *) log_error "Could not read the rejected build ids (status ${pipeline_status})"; return 2 ;;
    esac
}

usage_error() {
    log_error "Usage: status.sh record|reject|release|is-rejected BUILDS_DIRECTORY ... (see --help)"
    exit "${ERROR_EXIT_STATUS}"
}

main() {
    if [[ "${1:-}" == "--help" ]]; then
        show_help "${BASH_SOURCE[0]}"
        return 0
    fi

    # is-rejected keeps exit status 1 for "not rejected", so its errors exit 2
    if [[ "${1:-}" == "is-rejected" ]]; then
        ERROR_EXIT_STATUS=2
    fi
    if ! (require_command jq flock); then
        exit "${ERROR_EXIT_STATUS}"
    fi
    local command_name="${1:-}"
    [[ $# -ge 1 ]] && shift
    case "${command_name}" in
        record) [[ $# -ge 5 && $# -le 6 ]] || usage_error; record_attempt "$@" ;;
        reject) [[ $# -eq 3 ]] || usage_error; change_rejection "$1" "$2" rejected "$3" ;;
        release) [[ $# -eq 2 ]] || usage_error; change_rejection "$1" "$2" released ;;
        is-rejected)
            [[ $# -eq 2 ]] || usage_error
            if ! (require_build_id "$2"); then exit 2; fi
            local rejected_status=0
            is_rejected "$@" || rejected_status=$?
            exit "${rejected_status}"
            ;;
        *) usage_error ;;
    esac
}

main "$@"
