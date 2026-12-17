"""Streams the places Look Ahead uses out of an OpenStreetMap .pbf, one JSON object per line.

Run by scripts/import_places.php, which decides each place's category and upserts it into the
places table. This file only reads the PBF: it keeps the objects whose tags could make one of
the categories, gives each a single point, and passes on the few tags Waypoint reads.

    python extract_places.py utah-latest.osm.pbf > places.ndjson

A node is its own point. A way (a fuel station drawn as a building, a rest area drawn as an
area) is the average of its nodes. A multipolygon relation is the average of its outer rings.

Numbered motorway exits (highway=motorway_junction with a ref) and roads under construction
are passed on too. A construction way's point is its middle node, and its whole line goes
with it as "line": [[lat, lng], ...]; the importer cuts that down to 24 points.

A file over a gigabyte (a whole country) is cut down first: see prefilter().

Needs pyosmium 4 (scripts/places/requirements.txt). Counts go to stderr.
"""

import json
import os
import re
import sys
import tempfile

import osmium

# Above this, read the file through prefilter() instead of whole.
PREFILTER_BYTES = 1_000_000_000

# Key => values that can make a place. scripts/import_places.php has the category rules.
WANTED = {
    "amenity": {"fuel", "restaurant", "fast_food", "cafe", "sanitary_dump_station"},
    "highway": {"rest_area", "services"},
    "tourism": {"camp_site", "caravan_site", "attraction", "museum", "viewpoint", "information"},
    # Road Battle's landmarks: kept only when named.
    "historic": {"monument", "memorial", "battlefield", "fort", "ruins"},
    "natural": {"peak", "waterfall", "arch", "hot_spring", "water"},
    "landuse": {"reservoir"},
}

# Exits and roadworks, for Look Ahead. A junction counts only with an exit number (ref); a road
# under construction only of a class a driver meets (PlaceImporter::CONSTRUCTION_ROADS).
ROADS = {
    "motorway", "trunk", "primary", "secondary", "tertiary",
    "motorway_link", "trunk_link", "primary_link", "secondary_link", "tertiary_link",
}
CONSTRUCTION_VALUES = {"yes", "minor", "major", "widening", "bridge", "resurfacing"}
ROAD_FILTER = (
    [("highway", "motorway_junction"), ("highway", "construction")]
    + [("construction", value) for value in sorted(ROADS | CONSTRUCTION_VALUES)]
)

# Values above that only make a landmark, so an unnamed one is never passed on.
LANDMARK_ONLY = {
    "tourism": {"attraction", "museum", "viewpoint"},
    "historic": WANTED["historic"],
    "natural": WANTED["natural"],
    "landuse": WANTED["landuse"],
}

# A state welcome center (tourism=information, an office, named as one) is a rest area here.
WELCOME_NAME = re.compile(r"welcome cent(er|re)|(travel|tourist|state) information cent(er|re)|safety rest area", re.I)

# The only tags passed on: Waypoint never stores the rest. The rest-area ones (toilets, dog,
# capacity:*, maxstay, overnight, destination, direction...) say what a rest area has and which
# way it serves.
KEPT_TAGS = (
    "name", "brand", "operator",
    "amenity", "highway", "tourism", "information",
    "access", "hgv", "fuel:diesel", "fuel:HGV_diesel",
    "sanitary_dump_station", "caravans", "motorhome",
    "opening_hours",
    "historic", "natural", "water", "landuse", "ele",
    "ref", "junction:ref", "construction",
    "toilets", "toilets:wheelchair", "drinking_water", "dog", "picnic_table",
    "capacity:hgv", "capacity:caravans", "capacity:motorhome", "capacity:bus",
    "maxstay", "overnight", "fee", "destination", "direction", "description",
)


def is_junction(tags):
    return tags.get("highway") == "motorway_junction" and bool(
        tags.get("ref", "").strip() or tags.get("junction:ref", "").strip()
    )


def is_construction(tags):
    highway = tags.get("highway")
    construction = tags.get("construction")
    if highway == "construction":
        return construction is None or construction == "yes" or construction in ROADS
    return highway in ROADS and (construction in CONSTRUCTION_VALUES or construction in ROADS)


def is_welcome_center(tags):
    return (
        tags.get("tourism") == "information"
        and tags.get("information") in ("office", "visitor_centre")
        and bool(WELCOME_NAME.search(tags.get("name", "")))
    )


def wanted(tags):
    if is_junction(tags) or is_construction(tags):
        return True
    if tags.get("tourism") == "information":
        # Only a welcome center: OSM has a great many guideposts and boards.
        return is_welcome_center(tags) and tags.get("access") not in ("private", "no")
    if not any(tags.get(key) in values for key, values in WANTED.items()):
        return False
    # Wanted only as a landmark (every match is a landmark-only tag): needs a name.
    landmark_only = all(
        tags.get(key) not in values or tags.get(key) in LANDMARK_ONLY.get(key, ())
        for key, values in WANTED.items()
    )
    return bool(tags.get("name", "").strip()) or not landmark_only


def kept(tags):
    return {key: tags[key] for key in KEPT_TAGS if key in tags}


def average(points):
    points = [p for p in points if p is not None]
    if not points:
        return None
    return (sum(p[0] for p in points) / len(points), sum(p[1] for p in points) / len(points))


def location(node_ref):
    loc = node_ref.location
    return (loc.lat, loc.lon) if loc.valid() else None


def emit(out, osm_type, osm_id, point, tags, line=None):
    if point is None:
        return False
    record = {
        "osm_type": osm_type,
        "osm_id": osm_id,
        "lat": round(point[0], 7),
        "lng": round(point[1], 7),
        "tags": kept(tags),
    }
    if line:
        # A road under construction: its whole line (PlaceImporter cuts it down).
        record["line"] = [[round(p[0], 6), round(p[1], 6)] for p in line]
    out.write(json.dumps(record, ensure_ascii=False, separators=(",", ":")))
    out.write("\n")
    return True


def prefilter(path, tag_filter):
    """A temporary copy of the PBF holding only the objects wanted() keeps, plus what they refer
    to: a way's nodes, a relation's member ways and their nodes. Reading the whole file would
    store a location for every node in it (billions for the US, tens of GB of memory); this copy
    holds a few million. Two passes over the file: the objects, then what they reference."""
    handle, copy = tempfile.mkstemp(suffix=".osm.pbf", dir=os.path.dirname(os.path.abspath(path)))
    os.close(handle)
    try:
        with osmium.BackReferenceWriter(copy, ref_src=path, overwrite=True) as writer:
            for obj in osmium.FileProcessor(path).with_filter(tag_filter):
                if wanted({tag.k: tag.v for tag in obj.tags}):
                    writer.add(obj)
    except BaseException:
        os.remove(copy)
        raise
    return copy


def main(path):
    tag_filter = osmium.filter.TagFilter(*[(key, value) for key, values in WANTED.items() for value in values], *ROAD_FILTER)

    if os.path.getsize(path) <= PREFILTER_BYTES:
        extract(path, tag_filter)
        return

    copy = prefilter(path, tag_filter)
    try:
        extract(copy, tag_filter)
    finally:
        os.remove(copy)


def extract(path, tag_filter):
    out = sys.stdout
    counts = {"node": 0, "way": 0, "relation": 0, "skipped": 0, "junctions": 0, "construction": 0}

    # Locations are stored before the filter runs, so a kept way still finds its nodes.
    processor = (
        osmium.FileProcessor(path)
        .with_locations()
        .with_areas(tag_filter)
        .with_filter(tag_filter)
    )

    for obj in processor:
        tags = {tag.k: tag.v for tag in obj.tags}

        if not wanted(tags):
            continue

        if obj.is_node():
            point = (obj.location.lat, obj.location.lon) if obj.location.valid() else None
            kind = "node"
        elif obj.is_way():
            nodes = [location(n) for n in obj.nodes]
            kind = "way"
            if is_construction(tags):
                # On the road itself, not the middle of a bend: the middle node.
                line = [p for p in nodes if p is not None]
                point = line[len(line) // 2] if line else None
            else:
                point = average(nodes)
        elif obj.is_area():
            # Closed ways come through as ways above; only relations are taken from areas.
            if obj.from_way():
                continue
            point = average([location(n) for ring in obj.outer_rings() for n in ring])
            kind = "relation"
        else:
            continue

        if kind == "relation" and is_construction(tags):
            continue

        osm_id = obj.orig_id() if kind == "relation" else obj.id
        construction_line = line if kind == "way" and is_construction(tags) else None

        if emit(out, kind, osm_id, point, tags, construction_line):
            counts[kind] += 1
            counts["junctions"] += 1 if is_junction(tags) else 0
            counts["construction"] += 1 if construction_line else 0
        else:
            counts["skipped"] += 1

    out.flush()
    print(json.dumps(counts), file=sys.stderr)


if __name__ == "__main__":
    if len(sys.argv) != 2:
        print("usage: extract_places.py <file.osm.pbf>", file=sys.stderr)
        sys.exit(2)
    sys.stdout.reconfigure(encoding="utf-8", newline="\n")
    main(sys.argv[1])
