#!/bin/bash
#
# Description: Shared helpers for the geo build scripts; sourced, never executed.
#

log_info() { printf '[INFO] %s\n' "$*" >&2; }
log_error() { printf '[ERROR] %s\n' "$*" >&2; }

show_help() {
    local script_path="$1"
    sed -n '2,/^$/p' "${script_path}" | sed 's/^# \{0,1\}//' >&2
}

require_command() {
    local command_name
    for command_name in "$@"; do
        if ! command -v "${command_name}" >/dev/null 2>&1; then
            log_error "Required command not found: ${command_name}"
            exit 1
        fi
    done
}

require_file() {
    local file_path="$1"
    if [[ ! -s "${file_path}" ]]; then
        log_error "Required file missing or empty: ${file_path}"
        exit 1
    fi
}

require_build_id() {
    local build_id="$1"
    if [[ ! "${build_id}" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then
        log_error "Build id must be a date like 2026-10-27, got: ${build_id}"
        exit 1
    fi
}

# Prints the path of the region polygon, or fails when there is none.
region_file() {
    local regions_directory="$1"
    local region_name="$2"
    local region_path="${regions_directory}/${region_name}.geojson"
    if [[ ! -f "${region_path}" ]]; then
        log_error "Unknown region ${region_name}: ${region_path} is missing"
        return 1
    fi
    printf '%s\n' "${region_path}"
}

# Prints the region polygon paths of a comma-separated region list, one per line.
_region_files() {
    local regions_directory="$1"
    local regions="$2"
    local -a region_names
    IFS=',' read -ra region_names <<< "${regions}"
    local region_name
    for region_name in "${region_names[@]}"; do
        region_file "${regions_directory}" "${region_name}" || return 1
    done
}

# Prints the bounding box min_lon,min_lat,max_lon,max_lat that covers all given regions.
read_union_bbox() {
    local regions_directory="$1"
    local regions="$2"
    local region_paths_text
    region_paths_text="$(_region_files "${regions_directory}" "${regions}")" || return 1
    local -a region_paths
    mapfile -t region_paths <<< "${region_paths_text}"
    jq --slurp --raw-output '
        [.[].geometry.coordinates | .. | select(type == "array" and length == 2 and (.[0] | type) == "number")]
        | [(map(.[0]) | min), (map(.[1]) | min), (map(.[0]) | max), (map(.[1]) | max)]
        | map(tostring) | join(",")
    ' "${region_paths[@]}"
}

# Prints a GeoJSON FeatureCollection of the given regions, in the given order.
regions_feature_collection() {
    local regions_directory="$1"
    local regions="$2"
    local region_paths_text
    region_paths_text="$(_region_files "${regions_directory}" "${regions}")" || return 1
    local -a region_paths
    mapfile -t region_paths <<< "${region_paths_text}"
    jq --slurp --compact-output '{type: "FeatureCollection", features: .}' "${region_paths[@]}"
}
