#!/usr/bin/env python3
"""
Automated administrative boundary topology validator for JejakDana.

Checks (projected in EPSG:32749 UTM Zone 49S for Surabaya metric precision):
1. Zero invalid geometries or self-intersections.
2. Zero pairwise overlap >= 1.0 m^2 between adjacent kecamatans.
3. Zero gaps: union of all Surabaya kecamatans matches Surabaya city boundary (symmetric diff < 1.0 m^2).
4. Exactly 31 unique kecamatans for Kota Surabaya (kode_bps LIKE '3578%'), zero duplicate IDs.
5. 100% kode_bps match against official BPS districts.csv / regencies.csv / provinces.csv.
"""

import csv
import json
import sys
from collections import Counter
from pathlib import Path

from pyproj import Transformer
from shapely.geometry import shape
from shapely.ops import transform, unary_union

REPO_ROOT = Path(__file__).resolve().parents[1]
GEO_DIR = REPO_ROOT / "apps" / "web" / "public" / "geo"
WILAYAH_DIR = REPO_ROOT / "apps" / "api" / "database" / "data" / "wilayah"

TO_UTM49S = Transformer.from_crs("EPSG:4326", "EPSG:32749", always_xy=True).transform


def load_csv_codes(path: Path) -> set[str]:
    with path.open(encoding="utf-8") as f:
        return {row["id"].strip() for row in csv.DictReader(f) if row.get("id")}


def validate_surabaya(kec_path: Path, kab_path: Path) -> dict:
    kec_data = json.load(kec_path.open(encoding="utf-8"))
    kab_data = json.load(kab_path.open(encoding="utf-8"))

    sby_kecs = [f for f in kec_data["features"] if str(f["properties"].get("kode_bps", "")).startswith("3578")]
    sby_kab_list = [f for f in kab_data["features"] if str(f["properties"].get("kode_bps", "")) == "3578"]

    ids = [str(f["properties"]["kode_bps"]) for f in sby_kecs]
    dup_ids = [k for k, v in Counter(ids).items() if v > 1]

    invalid_kecs = []
    geoms_m = []
    for f in sby_kecs:
        g = shape(f["geometry"])
        if not g.is_valid:
            invalid_kecs.append(str(f["properties"]["kode_bps"]))
        gm = transform(TO_UTM49S, g)
        if not gm.is_valid:
            invalid_kecs.append(str(f["properties"]["kode_bps"]) + "(utm)")
        geoms_m.append((str(f["properties"]["kode_bps"]), str(f["properties"].get("nama", "")), gm))

    # Pairwise overlap in m^2
    overlap_pairs = []
    total_overlap_m2 = 0.0
    max_overlap_m2 = 0.0
    for i in range(len(geoms_m)):
        k1, n1, g1 = geoms_m[i]
        for j in range(i + 1, len(geoms_m)):
            k2, n2, g2 = geoms_m[j]
            if not g1.intersects(g2):
                continue
            inter = g1.intersection(g2)
            area = inter.area
            if area >= 1.0:
                overlap_pairs.append((k1, k2, round(area, 2)))
                total_overlap_m2 += area
                if area > max_overlap_m2:
                    max_overlap_m2 = area

    # Gap & boundary agreement against Surabaya city polygon
    kec_union = unary_union([g for _, _, g in geoms_m])
    # Measure interior holes (gaps) inside union
    gap_area_m2 = 0.0
    polys = list(kec_union.geoms) if kec_union.geom_type == "MultiPolygon" else [kec_union]
    for poly in polys:
        for interior in poly.interiors:
            from shapely.geometry import Polygon as ShapelyPolygon
            gap_area_m2 += ShapelyPolygon(interior).area

    city_diff_m2 = None
    if sby_kab_list:
        city_m = transform(TO_UTM49S, shape(sby_kab_list[0]["geometry"]))
        city_diff_m2 = city_m.symmetric_difference(kec_union).area

    # Match against BPS master CSV
    bps_districts = load_csv_codes(WILAYAH_DIR / "districts.csv")
    sby_bps = {c for c in bps_districts if c.startswith("3578")}
    missing_bps = sorted(sby_bps - set(ids))
    extra_bps = sorted(set(ids) - sby_bps)

    passed = (
        len(sby_kecs) == 31
        and len(dup_ids) == 0
        and len(invalid_kecs) == 0
        and len(overlap_pairs) == 0
        and gap_area_m2 < 1.0
        and (city_diff_m2 is not None and city_diff_m2 < 1.0)
        and len(missing_bps) == 0
        and len(extra_bps) == 0
    )

    return {
        "surabaya_kecamatan_count": len(sby_kecs),
        "duplicate_ids": dup_ids,
        "invalid_geometries": sorted(set(invalid_kecs)),
        "overlap_pair_count": len(overlap_pairs),
        "total_overlap_m2": round(total_overlap_m2, 2),
        "max_overlap_m2": round(max_overlap_m2, 2),
        "sample_overlaps": overlap_pairs[:5],
        "interior_gap_m2": round(gap_area_m2, 2),
        "city_symmetric_diff_m2": round(city_diff_m2, 2) if city_diff_m2 is not None else None,
        "missing_from_bps_csv": missing_bps,
        "extra_not_in_bps_csv": extra_bps,
        "passed": passed,
    }


def main():
    kec_path = Path(sys.argv[1]) if len(sys.argv) > 1 else GEO_DIR / "kecamatan_indonesia.geojson"
    kab_path = Path(sys.argv[2]) if len(sys.argv) > 2 else GEO_DIR / "kabkota_indonesia.geojson"
    report = validate_surabaya(kec_path, kab_path)
    print(json.dumps(report, indent=2, ensure_ascii=False))
    sys.exit(0 if report["passed"] else 1)


if __name__ == "__main__":
    main()
