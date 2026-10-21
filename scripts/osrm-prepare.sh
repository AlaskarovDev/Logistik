#!/usr/bin/env bash
# Download an OpenStreetMap extract and build OSRM (MLD) routing data.
# Usage: scripts/osrm-prepare.sh [geofabrik-path] (default: asia/azerbaijan)
set -euo pipefail
REGION="${1:-asia/azerbaijan}"
NAME="$(basename "$REGION")-latest"
DIR="${OSRM_DATA_DIR:-/opt/qsl-routing/osrm}"
IMAGE=ghcr.io/project-osrm/osrm-backend:v5.27.1

mkdir -p "$DIR" && cd "$DIR"
curl -fsSL -o "$NAME.osm.pbf" "https://download.geofabrik.de/$REGION-latest.osm.pbf"
docker run --rm -v "$DIR:/data" $IMAGE osrm-extract -p /opt/car.lua "/data/$NAME.osm.pbf"
docker run --rm -v "$DIR:/data" $IMAGE osrm-partition "/data/$NAME.osrm"
docker run --rm -v "$DIR:/data" $IMAGE osrm-customize "/data/$NAME.osrm"
echo "OSRM data ready in $DIR ($NAME). Set OSRM_DATASET=$NAME and COMPOSE_PROFILES=routing in .env"
