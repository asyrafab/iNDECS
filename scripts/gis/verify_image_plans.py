#!/usr/bin/env python3
"""
Verify PKM site boundaries against their georeferenced (.jgw) layout plan images.

Reads a JSONL file of items:
  {"site_id": "...", "image_path": "...", "world_path": "...", "boundary_gj": {...}}
Writes a JSONL file of image-plan verification metrics and verdicts:
  {"site_id": "...", "verdict": "plan_confirmed|plan_oversized_or_partial|plan_mismatch_no_content|plan_inconclusive|plan_unreadable", ...}
"""

from __future__ import annotations

import json
import sys
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from typing import Any

import numpy as np
from PIL import Image, ImageDraw

Image.MAX_IMAGE_PIXELS = None


def load_world_file(path: str) -> list[float] | None:
    try:
        text = Path(path).read_text(encoding="utf-8", errors="ignore")
        vals = [float(x) for x in text.split()[:6]]
        if len(vals) < 6:
            return None
        return vals
    except Exception:
        return None


def world_to_pixel(
    coords: list[list[float]],
    wf: list[float],
    scale_x: float,
    scale_y: float,
) -> list[tuple[float, float]]:
    a, d, b, e, c, f = wf
    det = a * e - b * d
    if abs(det) < 1e-12:
        return []
    pts: list[tuple[float, float]] = []
    for pt in coords:
        dx = float(pt[0]) - c
        dy = float(pt[1]) - f
        px = (e * dx - b * dy) / det
        py = (-d * dx + a * dy) / det
        pts.append((px * scale_x, py * scale_y))
    return pts


def rasterize_geojson(
    gj: dict[str, Any] | None,
    wf: list[float],
    w: int,
    h: int,
    scale_x: float,
    scale_y: float,
) -> tuple[np.ndarray, np.ndarray, float]:
    mask = Image.new("L", (w, h), 0)
    edge = Image.new("L", (w, h), 0)
    draw_m = ImageDraw.Draw(mask)
    draw_e = ImageDraw.Draw(edge)

    if not gj:
        return np.zeros((h, w), dtype=bool), np.zeros((h, w), dtype=bool), 0.0

    gtype = gj.get("type")
    if gtype == "Polygon":
        polys = [gj.get("coordinates", [])]
    elif gtype == "MultiPolygon":
        polys = gj.get("coordinates", [])
    else:
        polys = []

    total_px_area = 0.0
    edge_width = max(4, int(round(w * 0.015)))

    for poly in polys:
        if not poly:
            continue
        ext = world_to_pixel(poly[0], wf, scale_x, scale_y)
        if len(ext) >= 3:
            xs = np.array([p[0] for p in ext], dtype=np.float64)
            ys = np.array([p[1] for p in ext], dtype=np.float64)
            total_px_area += 0.5 * abs(
                float(np.dot(xs, np.roll(ys, -1)) - np.dot(ys, np.roll(xs, -1)))
            )
            draw_m.polygon(ext, fill=255)
            draw_e.line(ext + [ext[0]], fill=255, width=edge_width)
        for hole in poly[1:]:
            hp = world_to_pixel(hole, wf, scale_x, scale_y)
            if len(hp) >= 3:
                xs = np.array([p[0] for p in hp], dtype=np.float64)
                ys = np.array([p[1] for p in hp], dtype=np.float64)
                total_px_area = max(
                    0.0,
                    total_px_area
                    - 0.5
                    * abs(
                        float(np.dot(xs, np.roll(ys, -1)) - np.dot(ys, np.roll(xs, -1)))
                    ),
                )
                draw_m.polygon(hp, fill=0)

    mask_arr = np.array(mask) > 0
    edge_arr = np.array(edge) > 0
    in_frame_pct = (
        min(1.0, float(mask_arr.sum()) / total_px_area) if total_px_area > 1.0 else 0.0
    )
    return mask_arr, edge_arr, in_frame_pct


def evaluate_item(item: dict[str, Any]) -> dict[str, Any]:
    site_id = item["site_id"]
    image_path = item.get("image_path")
    world_path = item.get("world_path")
    boundary_gj = item.get("boundary_gj")

    if not image_path or not world_path or not boundary_gj:
        return {"site_id": site_id, "verdict": "plan_unreadable"}

    wf = load_world_file(world_path)
    if wf is None:
        return {"site_id": site_id, "verdict": "plan_unreadable"}

    try:
        with Image.open(image_path) as img:
            img = img.convert("RGB")
            orig_w, orig_h = img.size
            max_dim = 600
            ratio = min(1.0, max_dim / max(orig_w, orig_h))
            w = max(1, int(round(orig_w * ratio)))
            h = max(1, int(round(orig_h * ratio)))
            if ratio < 1.0:
                img = img.resize((w, h), Image.Resampling.BILINEAR)
            rgb = np.array(img, dtype=np.float32)
    except Exception:
        return {"site_id": site_id, "verdict": "plan_unreadable"}

    r, g, b = rgb[:, :, 0], rgb[:, :, 1], rgb[:, :, 2]
    cmax = np.maximum(np.maximum(r, g), b)
    cmin = np.minimum(np.minimum(r, g), b)
    sat = np.where(cmax > 0, (cmax - cmin) / np.maximum(cmax, 1.0), 0.0)

    # Colored plan content (chromatic fill/shading, excluding white margin & grey/black lines)
    color_mask = (sat > 0.14) & (cmax > 50)
    # Red or blue boundary-line strokes commonly used on Malaysian KM plans
    red_mask = (r > 150) & ((r - g) > 55) & ((r - b) > 55)
    blue_mask = (b > 140) & ((b - r) > 55) & ((b - g) > 35)
    bline_mask = red_mask | blue_mask

    b_mask, b_edge, in_frame_ratio = rasterize_geojson(boundary_gj, wf, w, h, ratio, ratio)

    total_pixels = w * h
    total_color = int(color_mask.sum())
    total_color_pct = (total_color / max(1, total_pixels)) * 100.0

    b_pixels = int(b_mask.sum())
    out_pixels = total_pixels - b_pixels
    in_color = int((b_mask & color_mask).sum())
    out_color = int(((~b_mask) & color_mask).sum())
    edge_pixels = int(b_edge.sum())
    edge_hits = int((b_edge & bline_mask).sum())

    in_frame_pct = in_frame_ratio * 100.0
    frame_share_pct = (b_pixels / max(1, total_pixels)) * 100.0
    inside_color_pct = (in_color / max(1, b_pixels)) * 100.0
    outside_color_pct = (out_color / max(1, out_pixels)) * 100.0
    contrast_ratio = inside_color_pct / max(outside_color_pct, 1.0)
    color_capture_pct = (in_color / max(1, total_color)) * 100.0 if total_color > 50 else None
    edge_red_blue_pct = (edge_hits / max(1, edge_pixels)) * 100.0

    # Determine image-plan verification verdict
    if in_frame_pct < 1.0 or b_pixels < 10:
        verdict = "plan_mismatch_no_content"
    elif in_frame_pct < 55.0 or frame_share_pct > 88.0:
        verdict = "plan_oversized_or_partial"
    elif total_color_pct >= 4.0 and inside_color_pct < 5.0 and edge_red_blue_pct < 1.0:
        verdict = "plan_mismatch_no_content"
    elif (
        in_frame_pct >= 80.0
        and frame_share_pct <= 85.0
        and (
            (inside_color_pct >= 16.0 and contrast_ratio >= 2.0)
            or (edge_red_blue_pct >= 2.5 and inside_color_pct >= 8.0)
            or (
                color_capture_pct is not None
                and color_capture_pct >= 45.0
                and inside_color_pct >= 12.0
            )
        )
    ):
        verdict = "plan_confirmed"
    else:
        verdict = "plan_inconclusive"

    return {
        "site_id": site_id,
        "verdict": verdict,
        "in_frame_pct": round(in_frame_pct, 1),
        "frame_share_pct": round(frame_share_pct, 1),
        "total_color_pct": round(total_color_pct, 1),
        "inside_color_pct": round(inside_color_pct, 1),
        "outside_color_pct": round(outside_color_pct, 1),
        "contrast_ratio": round(contrast_ratio, 2),
        "color_capture_pct": round(color_capture_pct, 1) if color_capture_pct is not None else None,
        "edge_red_blue_pct": round(edge_red_blue_pct, 1),
    }


def main() -> int:
    if len(sys.argv) < 3:
        sys.stderr.write("Usage: verify_image_plans.py <input.jsonl> <output.jsonl> [workers]\n")
        return 2

    in_path = Path(sys.argv[1])
    out_path = Path(sys.argv[2])
    workers = int(sys.argv[3]) if len(sys.argv) >= 4 else 6

    items: list[dict[str, Any]] = []
    with in_path.open("r", encoding="utf-8") as f:
        for line in f:
            line = line.strip()
            if line:
                items.append(json.loads(line))

    with ThreadPoolExecutor(max_workers=max(1, workers)) as pool:
        results = list(pool.map(evaluate_item, items))

    with out_path.open("w", encoding="utf-8") as f:
        for res in results:
            f.write(json.dumps(res, ensure_ascii=False) + "\n")

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
