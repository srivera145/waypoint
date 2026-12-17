"""Clips and merges OpenStreetMap PBFs for Waypoint's dev regions (scripts/build_regions.php).

    python pbf_tools.py clip --bbox=MIN_LON,MIN_LAT,MAX_LON,MAX_LAT OUT.osm.pbf IN.osm.pbf
    python pbf_tools.py merge OUT.osm.pbf IN.osm.pbf [IN2.osm.pbf ...]

clip keeps every way with at least one node inside the box, whole (all of its nodes, inside or
not), so a road that leaves the box is not cut short, as Geofabrik keeps roads that cross a state
line. Nodes inside the box are kept too, for the places along the way. Relations are dropped: a
connecting strip needs roads, not boundaries or routes.

merge writes its inputs as one sorted file with every object once: neighbouring state extracts
share the objects along their border.

Uses pyosmium (scripts/places/requirements.txt), from the places import's virtual environment.
"""

import argparse
import os
import sys

import osmium


def parse_bbox(text):
    try:
        values = [float(part) for part in text.split(",")]
    except ValueError:
        values = []

    if len(values) != 4 or values[0] >= values[2] or values[1] >= values[3]:
        raise argparse.ArgumentTypeError("expected min_lon,min_lat,max_lon,max_lat")

    return values


def clip(bbox, source, target):
    min_lon, min_lat, max_lon, max_lat = bbox
    inside = set()

    for node in osmium.FileProcessor(source, osmium.osm.NODE):
        location = node.location
        if location.valid() and min_lon <= location.lon <= max_lon and min_lat <= location.lat <= max_lat:
            inside.add(node.id)

    ways = set()
    needed = set(inside)

    for way in osmium.FileProcessor(source, osmium.osm.WAY):
        refs = [ref.ref for ref in way.nodes]
        if any(ref in inside for ref in refs):
            ways.add(way.id)
            needed.update(refs)

    if os.path.exists(target):
        os.remove(target)

    writer = osmium.SimpleWriter(target)
    nodes_written = ways_written = 0

    try:
        for obj in osmium.FileProcessor(source, osmium.osm.NODE | osmium.osm.WAY):
            if obj.is_node() and obj.id in needed:
                writer.add_node(obj)
                nodes_written += 1
            elif obj.is_way() and obj.id in ways:
                writer.add_way(obj)
                ways_written += 1
    finally:
        writer.close()

    print(f"clip {os.path.basename(source)}: {ways_written} ways, {nodes_written} nodes", file=sys.stderr)


class Forward:
    """Hands every object MergeInputReader yields to a writer."""

    def __init__(self, writer):
        self.writer = writer
        self.counts = {"node": 0, "way": 0, "relation": 0}

    def node(self, node):
        self.writer.add_node(node)
        self.counts["node"] += 1

    def way(self, way):
        self.writer.add_way(way)
        self.counts["way"] += 1

    def relation(self, relation):
        self.writer.add_relation(relation)
        self.counts["relation"] += 1


def merge(sources, target):
    reader = osmium.MergeInputReader()

    for source in sources:
        reader.add_file(source)

    if os.path.exists(target):
        os.remove(target)

    writer = osmium.SimpleWriter(target)
    forward = Forward(writer)

    try:
        reader.apply(forward, simplify=True)
    finally:
        writer.close()

    print(f"merge: {forward.counts}", file=sys.stderr)


def main():
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    commands = parser.add_subparsers(dest="command", required=True)

    clip_parser = commands.add_parser("clip")
    clip_parser.add_argument("--bbox", required=True, type=parse_bbox)
    clip_parser.add_argument("target")
    clip_parser.add_argument("source")

    merge_parser = commands.add_parser("merge")
    merge_parser.add_argument("target")
    merge_parser.add_argument("sources", nargs="+")

    args = parser.parse_args()

    if args.command == "clip":
        clip(args.bbox, args.source, args.target)
    else:
        merge(args.sources, args.target)


if __name__ == "__main__":
    main()
