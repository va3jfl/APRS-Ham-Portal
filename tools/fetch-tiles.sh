#!/bin/sh
#
# fetch-tiles.sh -- pre-cache OpenStreetMap tiles for the area around the
# station so the portal map shows real terrain even though clients have no
# internet.
#
# RUN THIS ON A MACHINE THAT HAS INTERNET, then copy assets/tiles/ to the
# gateway. The portal detects the directory and uses it automatically.
#
#   ./fetch-tiles.sh 45.42 -75.70 9 13 0.6
#                    lat   lon    z0 z1 degrees-radius
#
# Be considerate: the OSM tile servers are donated infrastructure. Keep the
# radius and zoom range small (the defaults are a few hundred tiles), do not
# re-run it needlessly, and read https://operations.osmfoundation.org/policies/tiles/
#
set -eu

[ $# -ge 2 ] || { echo "usage: $0 LAT LON [zoom_from] [zoom_to] [radius_deg]"; exit 1; }
LAT=$1
LON=$2
Z0=${3:-9}
Z1=${4:-13}
RAD=${5:-0.6}

OUT="$(dirname "$0")/../assets/tiles"
UA="HamPortal-tile-prefetch/1.0 (amateur radio captive portal; one-time local cache)"

command -v curl >/dev/null || { echo "curl is required"; exit 1; }

total=0
z=$Z0
while [ "$z" -le "$Z1" ]; do
  n=$(awk "BEGIN{print 2^$z}")
  x0=$(awk "BEGIN{printf \"%d\", int((($LON-$RAD)+180)/360*$n)}")
  x1=$(awk "BEGIN{printf \"%d\", int((($LON+$RAD)+180)/360*$n)}")
  y0=$(awk "BEGIN{r=($LAT+$RAD)*atan2(0,-1)/180; printf \"%d\", int((1-log((sin(r)/cos(r))+(1/cos(r)))/atan2(0,-1))/2*$n)}")
  y1=$(awk "BEGIN{r=($LAT-$RAD)*atan2(0,-1)/180; printf \"%d\", int((1-log((sin(r)/cos(r))+(1/cos(r)))/atan2(0,-1))/2*$n)}")

  x=$x0
  while [ "$x" -le "$x1" ]; do
    y=$y0
    while [ "$y" -le "$y1" ]; do
      d="$OUT/$z/$x"
      f="$d/$y.png"
      if [ ! -f "$f" ]; then
        mkdir -p "$d"
        if curl -fsS -A "$UA" -o "$f" "https://tile.openstreetmap.org/$z/$x/$y.png"; then
          total=$((total+1))
          printf '\r  fetched %d tiles (z%s)  ' "$total" "$z"
          sleep 0.12
        else
          rm -f "$f"
          echo "\n  skipped $z/$x/$y"
        fi
      fi
      y=$((y+1))
    done
    x=$((x+1))
  done
  z=$((z+1))
done

printf '\nDone. %d new tiles in %s\n' "$total" "$OUT"
echo "Copy that directory to the gateway and the portal will use it automatically."
