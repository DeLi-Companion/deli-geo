#!/bin/bash
#
# Description: Downloads a Geofabrik .poly file of a German region and writes it as a GeoJSON Feature to build/regions/NAME.geojson.
#
# Usage: poly_to_geojson.sh NAME   (for example rheinland-pfalz)
#
# Requirements:
#   - curl, awk, jq
#
# Variables (with defaults):
#   DELI_GEO_POLY_BASE_URL   Directory that serves the .poly files (default: https://download.geofabrik.de/europe/germany)
#

set -euo pipefail
set -o errtrace
IFS=$'\n\t'

SCRIPT_DIRECTORY="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
readonly SCRIPT_DIRECTORY
readonly REGIONS_DIRECTORY="${SCRIPT_DIRECTORY}/../regions"
readonly COORDINATE_DECIMALS=5
# shellcheck source=../scripts/common.sh
source "${SCRIPT_DIRECTORY}/../scripts/common.sh"
trap 'log_error "Failed in ${BASH_SOURCE[0]} at line ${LINENO}"' ERR

DELI_GEO_POLY_BASE_URL="${DELI_GEO_POLY_BASE_URL:-https://download.geofabrik.de/europe/germany}"

# Prints one line per ring: "outer" or "hole", a tab, then "lon lat" pairs separated by spaces.
poly_rings() {
    awk -v decimals="${COORDINATE_DECIMALS}" '
        function flush() {
            if (kind != "") { print kind "\t" coordinates }
            kind = ""; coordinates = ""
        }
        NR == 1 { next }
        $1 == "END" { if (kind == "") { exit } flush(); next }
        NF == 1 { kind = (substr($1, 1, 1) == "!") ? "hole" : "outer"; next }
        NF == 2 {
            pair = sprintf("%.*f %.*f", decimals, $1, decimals, $2)
            coordinates = (coordinates == "") ? pair : coordinates " " pair
        }
    ' "$1"
}

main() {
    if [[ "${1:-}" == "--help" ]]; then
        show_help "${BASH_SOURCE[0]}"
        return 0
    fi
    if [[ $# -ne 1 ]]; then
        log_error "Usage: poly_to_geojson.sh NAME"
        exit 1
    fi

    require_command curl awk jq

    local region_name="$1"
    local source_url="${DELI_GEO_POLY_BASE_URL}/${region_name}.poly"
    local poly_file
    poly_file="$(mktemp)"
    trap 'rm -f "${poly_file}"' RETURN

    log_info "Downloading ${source_url}"
    curl --fail --location --silent --show-error --output "${poly_file}" "${source_url}"

    local output_file="${REGIONS_DIRECTORY}/${region_name}.geojson"
    poly_rings "${poly_file}" | jq --raw-input --null-input --compact-output \
        --arg name "${region_name}" \
        --arg source "${source_url}" '
        [inputs | split("\t") | {kind: .[0], ring: (.[1] | split(" ") | map(tonumber) | [_nwise(2)])}]
        | map(.ring |= (if .[0] == .[-1] then . else . + [.[0]] end)) as $rings
        | (reduce $rings[] as $entry ([];
            if $entry.kind == "hole" and length > 0 then .[-1] += [$entry.ring] else . + [[$entry.ring]] end)) as $polygons
        | if ($polygons | length) == 0 then error("No rings found") else . end
        | {
            type: "Feature",
            properties: {name: $name, source: $source},
            geometry: (if ($polygons | length) == 1
                then {type: "Polygon", coordinates: $polygons[0]}
                else {type: "MultiPolygon", coordinates: $polygons} end)
        }' > "${output_file}.partial"
    mv "${output_file}.partial" "${output_file}"
    log_info "Wrote ${output_file}"
}

main "$@"
