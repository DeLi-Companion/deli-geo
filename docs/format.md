# Geo build format

A geo build is one directory named after its UTC build date (`YYYY-MM-DD`). Consumers only use a directory that contains `manifest.json`; the build is written to `.<build id>.partial/` first and renamed when complete.

## Format version 1

```
2026-10-27/
├── manifest.json
├── SHA256SUMS
├── addresses.geojsonseq.gz
├── postcode-areas.geojsonseq.gz
├── valhalla/
│   ├── valhalla_tiles.tar
│   ├── admins.sqlite
│   └── valhalla.json
└── map/
    ├── map.pmtiles
    ├── fonts/        MapLibre glyph ranges: Noto Sans Regular, Medium, Italic, OFL.txt
    └── sprites/      v4 light and dark sprites (1x and 2x)
```

### `manifest.json`

| Field | Type | Meaning |
| --- | --- | --- |
| `format_version` | integer | Version of this format, currently `1` |
| `build_id` | string | Build date `YYYY-MM-DD`; equals the directory name |
| `created_at` | string | UTC time the build finished, `YYYY-MM-DDTHH:MM:SSZ` |
| `regions` | array | Regions covered by tiles and map, cut along `build/regions/<name>.geojson`: `{ "name": "berlin", "bbox": [min_lon, min_lat, max_lon, max_lat] }`, the bounding box of the polygon |
| `smoke_addresses` | array | Optional. Public addresses that exist in the data of the selected regions, for smoke tests of address lookups: a list of `{ "postal_code": "10115", "street_name": "Invalidenstraße", "house_number": "43" }`, three string fields each, in region order |
| `sources` | object | Where the data came from: `osm` (`url`, `md5`, `last_modified`), `basemap` (`url`), `assets` (`url`, `sha256`) |
| `files` | object | Role → path relative to the build directory: `addresses`, `postcode_areas`, `valhalla_tiles`, `valhalla_admins`, `valhalla_config`, `map`, `map_fonts`, `map_sprites` |
| `checksums_file` | string | `SHA256SUMS`: SHA-256 of every file in the build, in `sha256sum` format with paths relative to the build directory |

### Data files

`addresses.geojsonseq.gz` and `postcode-areas.geojsonseq.gz` are gzip-compressed GeoJSON text sequences: one GeoJSON `Feature` per line (RFC 8142 without the record separator; readers tolerate a leading `0x1E`). Coordinates are WGS 84 (EPSG:4326).

- Addresses: every OpenStreetMap node, way or relation with `addr:housenumber`, as `Point` or `(Multi)Polygon`. Properties are limited to `addr:housenumber`, `addr:street`, `addr:place`, `addr:postcode` and `addr:city`.
- Postcode areas: every `boundary=postal_code` relation as `(Multi)Polygon` with its `postal_code` property. The loader uses them to fill a missing `addr:postcode`.

`valhalla/valhalla.json` expects the `valhalla/` directory mounted at `/data` inside the Valhalla container.

## Status file

`builds/status.json` sits next to the build directories and is owned by `build/scripts/status.sh`. It is not part of a build and has no `format_version`.

```json
{
  "attempts": [
    {
      "kind": "build",
      "build_id": "2026-10-27",
      "outcome": "failed",
      "started_at": "2026-10-27T01:00:03Z",
      "finished_at": "2026-10-27T02:14:40Z",
      "failed_step": "tiles",
      "reason": null
    }
  ],
  "rejected_build_ids": ["2026-10-20"]
}
```

| Field | Meaning |
| --- | --- |
| `attempts` | Newest last, at most the newest 50 |
| `kind` | `build`, `activation` or `rejection` |
| `outcome` | `build`: `published` or `failed`. `activation`: `activated`, `switched_back` (failed, previous tiles serve again), `unhealthy` (failed, previous tiles are unhealthy too or there were none) or `deferred` (a host wrapper postponed the activation, for example inside a busy window). `rejection`: `rejected` or `released` |
| `started_at`, `finished_at` | UTC `YYYY-MM-DDTHH:MM:SSZ`; `finished_at` is the time the attempt was recorded |
| `failed_step` | For a failed build the build step (`download`, `addresses`, `postcode_areas`, `tiles`, `map` or `publish`) or `upload` (written by a host wrapper); `status.sh record` accepts any `^[a-z_]+$`. `null` otherwise |
| `reason` | Text of a rejection; `null` otherwise |
| `rejected_build_ids` | Builds that tile activation refuses; a build is added when its activation fails, with the reason `tile smoke test failed` or `tile activation failed` (Valhalla did not start) |

A failed build is recorded with its build id although no build directory exists. A run that is refused before the first step (lock held, build id already exists, invalid build id) records nothing. Writes are serialized with `flock` on `builds/.status.lock` and replace the file atomically. A missing file counts as empty; a corrupt file is kept as `status.json.corrupt` and replaced on the next write.

`status.sh reject BUILDS_DIRECTORY BUILD_ID REASON` and `status.sh release BUILDS_DIRECTORY BUILD_ID` change the rejection list by hand; `status.sh is-rejected` answers with exit status 0 (rejected) or 1 (not rejected); any error, including a failing `jq`, exits 2.

Rejection is keyed by build id. Recording a build as `published` removes its id from `rejected_build_ids` (the build directory was deleted and the id built again); the history keeps the earlier entries.

`.status.lock` and `.activation.lock` are opened for writing. The build container and the host scripts must run as the same uid (the image runs as `1000:1000`); a lock file created by another uid blocks the other side.

## Versioning

- A change that existing readers cannot read raises `format_version`.
- The geo build raises `format_version` only after the consuming application runs a library version that reads it.
- The loader accepts the current version N and N−1, so a build and an application can be updated independently.

## Licences

Address, postcode, routing and map data are derived from OpenStreetMap: © OpenStreetMap contributors, available under the Open Database License (ODbL). A publicly distributed derived database must be offered under the ODbL as well. The fonts are Noto Sans under the SIL Open Font License (`map/fonts/OFL.txt`).
