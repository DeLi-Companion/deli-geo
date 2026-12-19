#!/bin/bash
#
# Description: Smoke-tests Valhalla (matrix, route, right-hand traffic along the route) and VROOM (one optimized tour) with fixed coordinates of each selected region.
#
# Requirements:
#   - curl, jq
#
# Variables (with defaults):
#   DELI_GEO_VALHALLA_URL     Valhalla base URL (default: http://localhost:8002)
#   DELI_GEO_VROOM_URL        VROOM base URL (default: http://localhost:3000)
#   DELI_GEO_SMOKE_REGIONS    Comma-separated regions whose smoke coordinates are used, one after the other (default: berlin)
#

set -euo pipefail
set -o errtrace
IFS=$'\n\t'

SCRIPT_DIRECTORY="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
readonly SCRIPT_DIRECTORY
readonly REGIONS_DIRECTORY="${SCRIPT_DIRECTORY}/../regions"
# shellcheck source=../scripts/common.sh
source "${SCRIPT_DIRECTORY}/../scripts/common.sh"
trap 'log_error "Failed in ${BASH_SOURCE[0]} at line ${LINENO}"' ERR

DELI_GEO_VALHALLA_URL="${DELI_GEO_VALHALLA_URL:-http://localhost:8002}"
DELI_GEO_VROOM_URL="${DELI_GEO_VROOM_URL:-http://localhost:3000}"
DELI_GEO_SMOKE_REGIONS="${DELI_GEO_SMOKE_REGIONS:-berlin}"

post_json() {
    local url="$1"
    local body="$2"
    curl --fail-with-body --silent --show-error --max-time 60 \
        --header 'Content-Type: application/json' --data "${body}" "${url}"
}

check_matrix() {
    local smoke_file="$1"
    local request
    request="$(jq '([.depot] + .stops | map({lon: .[0], lat: .[1]})) as $locations
        | {sources: $locations, targets: $locations, costing: "auto", verbose: true}' "${smoke_file}")"
    local response
    if ! response="$(post_json "${DELI_GEO_VALHALLA_URL}/sources_to_targets" "${request}")"; then
        log_error "Valhalla matrix request failed: ${response}"
        return 1
    fi
    if ! jq --exit-status '[.sources_to_targets[][] | select(.from_index != .to_index) | .time]
        | length > 0 and all(. != null and . > 0)' <<< "${response}" >/dev/null; then
        log_error "Valhalla matrix has unreachable pairs: ${response}"
        return 1
    fi
    log_info "Valhalla matrix OK"
}

check_route() {
    local smoke_file="$1"
    local request
    request="$(jq '{locations: [.depot, .stops[0]] | map({lon: .[0], lat: .[1]}), costing: "auto"}' "${smoke_file}")"
    local response
    if ! response="$(post_json "${DELI_GEO_VALHALLA_URL}/route" "${request}")"; then
        log_error "Valhalla route request failed: ${response}"
        return 1
    fi
    if ! jq --exit-status '.trip.status == 0' <<< "${response}" >/dev/null; then
        log_error "Valhalla route failed: ${response}"
        return 1
    fi
    log_info "Valhalla route OK"
    check_right_hand_traffic "$(jq --raw-output '.trip.legs[0].shape' <<< "${response}")"
}

check_right_hand_traffic() {
    local route_shape="$1"
    local request
    request="$(jq --null-input --arg shape "${route_shape}" '{
        encoded_polyline: $shape,
        shape_match: "edge_walk",
        costing: "auto",
        filters: {attributes: ["edge.drive_on_right"], action: "include"}
    }')"
    local response
    if ! response="$(post_json "${DELI_GEO_VALHALLA_URL}/trace_attributes" "${request}")"; then
        log_error "Valhalla trace_attributes request failed: ${response}"
        return 1
    fi
    if ! jq --exit-status '(.edges | length) > 0 and all(.edges[]; .drive_on_right == true)' <<< "${response}" >/dev/null; then
        log_error "Valhalla treats the route as left-hand traffic: $(jq --compact-output '[.edges[]?.drive_on_right] | group_by(.) | map({drive_on_right: .[0], edges: length})' <<< "${response}")"
        return 1
    fi
    log_info "Valhalla right-hand traffic OK"
}

check_optimization() {
    local smoke_file="$1"
    local request
    request="$(jq '{
        vehicles: [{id: 1, profile: "auto", start: .depot, end: .depot}],
        jobs: (.stops | to_entries | map({id: (.key + 1), location: .value}))
    }' "${smoke_file}")"
    local response
    if ! response="$(post_json "${DELI_GEO_VROOM_URL}/" "${request}")"; then
        log_error "VROOM optimization request failed: ${response}"
        return 1
    fi
    if ! jq --exit-status '.code == 0 and .summary.unassigned == 0 and (.routes | length) == 1' <<< "${response}" >/dev/null; then
        log_error "VROOM optimization failed: ${response}"
        return 1
    fi
    log_info "VROOM optimization OK"
}

check_region() {
    local smoke_file="$1"
    check_matrix "${smoke_file}" && check_route "${smoke_file}" && check_optimization "${smoke_file}"
}

main() {
    if [[ "${1:-}" == "--help" ]]; then
        show_help "${BASH_SOURCE[0]}"
        return 0
    fi

    require_command curl jq

    local -a region_names
    IFS=',' read -ra region_names <<< "${DELI_GEO_SMOKE_REGIONS}"
    local region_name smoke_file
    for region_name in "${region_names[@]}"; do
        smoke_file="${REGIONS_DIRECTORY}/${region_name}.smoke.json"
        require_file "${smoke_file}"
        if ! check_region "${smoke_file}"; then
            log_error "Smoke test failed for region ${region_name}"
            return 1
        fi
        log_info "Smoke test passed for ${region_name}"
    done
}

main "$@"
