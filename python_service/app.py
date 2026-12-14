"""
ProStock Python Intelligence & Utility Microservice
---------------------------------------------------
Stateless ASGI service powered by Starlette + Uvicorn, designed to run locally
or on free tiers (Render / Vercel / Hugging Face Spaces) alongside the PHP app.
Receives JSON data from PHP so it works seamlessly even when MySQL is local-only
(such as XAMPP or InfinityFree shared hosting).
"""

from __future__ import annotations

import io
import math
import re
from collections import Counter, defaultdict
from datetime import datetime, timezone

import numpy as np
import pandas as pd
import qrcode
import xlsxwriter
from scipy.stats import linregress
from starlette.applications import Starlette
from starlette.requests import Request
from starlette.responses import JSONResponse, Response
from starlette.routing import Route


def _tokenize_with_ngrams(text: str) -> list[str]:
    cleaned = re.sub(r"[^a-z0-9\s]+", " ", (text or "").lower())
    words = [w for w in cleaned.split() if len(w) >= 2]
    tokens = list(words)
    # Character 3-grams give natural typo tolerance ("wireles", "headfone", "coffe")
    for w in words:
        if len(w) >= 3:
            padded = f"^{w}$"
            for i in range(len(padded) - 2):
                tokens.append(padded[i : i + 3])
    return tokens


async def health(request: Request) -> JSONResponse:
    return JSONResponse(
        {
            "ok": True,
            "service": "prostock-python-service",
            "features": [
                "search-rank",
                "recommend",
                "supplier-forecast",
                "export-excel",
                "qr",
            ],
        }
    )


async def search_rank(request: Request) -> JSONResponse:
    """TF-IDF + character n-gram cosine similarity ranking for product search & chatbot."""
    body = await request.json()
    query = str(body.get("query") or "").strip()
    products = body.get("products") or []
    limit = max(1, min(20, int(body.get("limit") or 4)))

    if not query or not products:
        return JSONResponse({"ok": True, "results": []})

    docs_tokens = []
    for p in products:
        text = " ".join(
            [
                str(p.get("name") or ""),
                str(p.get("name") or ""),  # double-weight title
                str(p.get("category") or ""),
                str(p.get("store_name") or ""),
                str(p.get("description") or ""),
            ]
        )
        docs_tokens.append(_tokenize_with_ngrams(text))

    q_tokens = _tokenize_with_ngrams(query)
    if not q_tokens:
        return JSONResponse({"ok": True, "results": []})

    n_docs = len(docs_tokens)
    df: Counter[str] = Counter()
    for toks in docs_tokens:
        df.update(set(toks))

    def tfidf_vec(toks: list[str]) -> dict[str, float]:
        tf = Counter(toks)
        vec: dict[str, float] = {}
        for t, count in tf.items():
            idf = math.log((n_docs + 1) / (df.get(t, 0) + 1)) + 1.0
            vec[t] = (1.0 + math.log(count)) * idf
        norm = math.sqrt(sum(v * v for v in vec.values())) or 1.0
        return {k: v / norm for k, v in vec.items()}

    q_vec = tfidf_vec(q_tokens)
    scored = []
    for p, toks in zip(products, docs_tokens):
        d_vec = tfidf_vec(toks)
        sim = sum(q_vec.get(t, 0.0) * d_vec.get(t, 0.0) for t in q_vec)
        if sim > 0.06:
            stock_bonus = 0.05 if int(p.get("stock_quantity") or 0) > 0 else -0.05
            scored.append({"id": int(p["id"]), "score": round(float(sim + stock_bonus), 4)})

    scored.sort(key=lambda x: x["score"], reverse=True)
    return JSONResponse({"ok": True, "results": scored[:limit]})


async def recommend(request: Request) -> JSONResponse:
    """Co-purchase association & category similarity engine for Buyers."""
    body = await request.json()
    target_ids = {int(x) for x in (body.get("target_ids") or [])}
    products = body.get("products") or []
    baskets = body.get("order_baskets") or []
    limit = max(1, min(12, int(body.get("limit") or 4)))

    if not target_ids or not products:
        return JSONResponse({"ok": True, "recommendations": []})

    prod_map = {int(p["id"]): p for p in products}
    target_cats = {prod_map[tid].get("category_id") for tid in target_ids if tid in prod_map}

    # Count basket co-occurrences
    co_counts: Counter[int] = Counter()
    item_freq: Counter[int] = Counter()
    for basket in baskets:
        bset = {int(x) for x in basket}
        for item in bset:
            item_freq[item] += 1
        if bset & target_ids:
            for item in bset - target_ids:
                co_counts[item] += 1

    recs = []
    for pid, p in prod_map.items():
        if pid in target_ids or int(p.get("stock_quantity") or 0) <= 0:
            continue
        co = co_counts.get(pid, 0)
        freq = max(1, item_freq.get(pid, 1))
        same_cat = 1.0 if p.get("category_id") in target_cats else 0.0
        rating = float(p.get("avg_rating") or 0.0)
        jaccard = co / (freq + sum(item_freq.get(t, 1) for t in target_ids) - co + 1)
        score = co * 2.5 + jaccard * 3.0 + same_cat * 1.1 + rating * 0.15
        reason = "Frequently bought together" if co > 0 else ("Same category pick" if same_cat else "Popular pairing")
        recs.append({"id": pid, "score": round(score, 4), "reason": reason, "co_count": co})

    recs.sort(key=lambda r: (r["score"], r["co_count"]), reverse=True)
    return JSONResponse({"ok": True, "recommendations": recs[:limit]})


async def supplier_forecast(request: Request) -> JSONResponse:
    """Pandas + SciPy demand velocity, trend slope, and stockout forecasting for Suppliers."""
    body = await request.json()
    products = body.get("products") or []
    sales = body.get("sales") or []
    target_days = max(7, min(60, int(body.get("horizon_days") or 21)))

    if not products:
        return JSONResponse(
            {
                "ok": True,
                "summary": {
                    "critical_count": 0,
                    "reorder_count": 0,
                    "total_recommended_units": 0,
                    "estimated_restock_value": 0.0,
                },
                "items": [],
            }
        )

    now = pd.Timestamp(datetime.now(timezone.utc)).tz_localize(None)
    cutoff_30 = now - pd.Timedelta(days=30)

    if sales:
        df_sales = pd.DataFrame(sales)
        df_sales["product_id"] = pd.to_numeric(df_sales["product_id"], errors="coerce")
        df_sales["quantity"] = pd.to_numeric(df_sales["quantity"], errors="coerce").fillna(0)
        df_sales["created_at"] = pd.to_datetime(df_sales["created_at"], errors="coerce").dt.tz_localize(None)
        df_sales = df_sales.dropna(subset=["product_id", "created_at"])
        df_30 = df_sales[df_sales["created_at"] >= cutoff_30]
    else:
        df_sales = pd.DataFrame(columns=["product_id", "quantity", "created_at"])
        df_30 = df_sales

    items_out = []
    critical_count = 0
    reorder_count = 0
    total_units = 0
    est_value = 0.0

    for p in products:
        pid = int(p["id"])
        stock = max(0, int(p.get("stock_quantity") or 0))
        price = float(p.get("price") or 0.0)

        p_30 = df_30[df_30["product_id"] == pid] if not df_30.empty else df_30
        sold_30 = int(p_30["quantity"].sum()) if not p_30.empty else 0
        velocity = sold_30 / 30.0

        # Trend via linear regression over 4 weekly buckets (last 28 days)
        trend = "Steady"
        if not p_30.empty and sold_30 >= 2:
            buckets = [0.0, 0.0, 0.0, 0.0]
            for _, row in p_30.iterrows():
                days_ago = max(0, int((now - row["created_at"]).days))
                week_idx = min(3, days_ago // 7)
                buckets[3 - week_idx] += float(row["quantity"])
            if sum(buckets) > 0:
                res = linregress([0, 1, 2, 3], buckets)
                if res.slope > 0.35:
                    trend = "Rising"
                elif res.slope < -0.35:
                    trend = "Cooling"

        if velocity > 0:
            days_left = round(stock / velocity, 1)
            target_stock = math.ceil(velocity * target_days)
            reorder_qty = max(0, target_stock - stock)
        else:
            days_left = None
            reorder_qty = max(0, 15 - stock) if stock < 5 else 0

        if stock == 0 or (days_left is not None and days_left <= 5):
            urgency = "Critical"
            critical_count += 1
        elif stock < 10 or (days_left is not None and days_left <= 14):
            urgency = "Reorder Soon"
            reorder_count += 1
        elif velocity == 0 and stock >= 10:
            urgency = "Slow Moving"
        else:
            urgency = "Healthy"

        total_units += reorder_qty
        est_value += reorder_qty * price

        items_out.append(
            {
                "id": pid,
                "name": str(p.get("name") or ""),
                "stock": stock,
                "price": price,
                "sold_30d": sold_30,
                "daily_velocity": round(velocity, 2),
                "days_until_stockout": days_left,
                "recommended_reorder": int(reorder_qty),
                "urgency": urgency,
                "trend": trend,
            }
        )

    urgency_rank = {"Critical": 0, "Reorder Soon": 1, "Healthy": 2, "Slow Moving": 3}
    items_out.sort(key=lambda x: (urgency_rank.get(x["urgency"], 9), -(x["sold_30d"]), x["stock"]))

    return JSONResponse(
        {
            "ok": True,
            "summary": {
                "critical_count": critical_count,
                "reorder_count": reorder_count,
                "total_recommended_units": total_units,
                "estimated_restock_value": round(est_value, 2),
            },
            "items": items_out,
        }
    )


async def export_excel(request: Request) -> Response:
    """Generate a formatted multi-sheet Excel (.xlsx) workbook with embedded chart via XlsxWriter."""
    body = await request.json()
    store_name = str(body.get("store_name") or "ProStock Store")
    products = body.get("products") or []
    orders = body.get("orders") or []
    forecast = body.get("forecast") or []

    buf = io.BytesIO()
    wb = xlsxwriter.Workbook(buf, {"in_memory": True})

    # Formats
    title_fmt = wb.add_format({"bold": True, "font_size": 15, "font_color": "#0F172A"})
    sub_fmt = wb.add_format({"font_size": 10, "font_color": "#64748B"})
    hdr_fmt = wb.add_format({"bold": True, "bg_color": "#1E3A8A", "font_color": "#FFFFFF", "border": 1, "align": "left"})
    curr_fmt = wb.add_format({"num_format": "₹#,##0.00", "border": 1})
    int_fmt = wb.add_format({"num_format": "#,##0", "border": 1})
    cell_fmt = wb.add_format({"border": 1})
    crit_fmt = wb.add_format({"bold": True, "bg_color": "#FEE2E2", "font_color": "#991B1B", "border": 1})
    warn_fmt = wb.add_format({"bold": True, "bg_color": "#FEF3C7", "font_color": "#92400E", "border": 1})
    ok_fmt = wb.add_format({"bold": True, "bg_color": "#D1FAE5", "font_color": "#065F46", "border": 1})

    # Sheet 1: Inventory & Python Restock Forecast
    ws_inv = wb.add_worksheet("Inventory & Forecast")
    ws_inv.write("A1", f"{store_name} — Inventory & Restock Forecast", title_fmt)
    ws_inv.write("A2", f"Generated {datetime.now().strftime('%Y-%m-%d %H:%M')} via Python XlsxWriter", sub_fmt)

    inv_headers = ["Product ID", "Product Name", "Price", "Current Stock", "Sold (30d)", "Daily Velocity", "Days Left", "Suggested Reorder", "Urgency", "Trend"]
    for col, h in enumerate(inv_headers):
        ws_inv.write(3, col, h, hdr_fmt)

    fc_map = {int(f["id"]): f for f in forecast}
    for row_idx, p in enumerate(products, start=4):
        pid = int(p["id"])
        fc = fc_map.get(pid, {})
        urgency = str(fc.get("urgency") or ("Critical" if int(p.get("stock_quantity") or 0) == 0 else "Healthy"))
        u_fmt = crit_fmt if urgency == "Critical" else (warn_fmt if urgency == "Reorder Soon" else ok_fmt)
        days_left = fc.get("days_until_stockout")

        ws_inv.write_number(row_idx, 0, pid, int_fmt)
        ws_inv.write_string(row_idx, 1, str(p.get("name") or ""), cell_fmt)
        ws_inv.write_number(row_idx, 2, float(p.get("price") or 0), curr_fmt)
        ws_inv.write_number(row_idx, 3, int(p.get("stock_quantity") or 0), int_fmt)
        ws_inv.write_number(row_idx, 4, int(fc.get("sold_30d") or 0), int_fmt)
        ws_inv.write_number(row_idx, 5, float(fc.get("daily_velocity") or 0.0), cell_fmt)
        ws_inv.write(row_idx, 6, days_left if days_left is not None else "N/A", cell_fmt)
        ws_inv.write_number(row_idx, 7, int(fc.get("recommended_reorder") or 0), int_fmt)
        ws_inv.write_string(row_idx, 8, urgency, u_fmt)
        ws_inv.write_string(row_idx, 9, str(fc.get("trend") or "Steady"), cell_fmt)

    ws_inv.set_column("A:A", 11)
    ws_inv.set_column("B:B", 34)
    ws_inv.set_column("C:J", 16)

    # Embedded bar chart of top stocked/selling products
    if products:
        max_chart_row = min(3 + len(products), 13)
        chart = wb.add_chart({"type": "column"})
        chart.add_series(
            {
                "name": "Current Stock",
                "categories": ["Inventory & Forecast", 4, 1, max_chart_row, 1],
                "values": ["Inventory & Forecast", 4, 3, max_chart_row, 3],
                "fill": {"color": "#2563EB"},
            }
        )
        chart.add_series(
            {
                "name": "Suggested Reorder",
                "categories": ["Inventory & Forecast", 4, 1, max_chart_row, 1],
                "values": ["Inventory & Forecast", 4, 7, max_chart_row, 7],
                "fill": {"color": "#059669"},
            }
        )
        chart.set_title({"name": "Stock vs Suggested Reorder"})
        chart.set_size({"width": 640, "height": 320})
        ws_inv.insert_chart(len(products) + 6, 1, chart)

    # Sheet 2: Store Orders
    ws_ord = wb.add_worksheet("Store Orders")
    ws_ord.write("A1", f"{store_name} — Store Orders & Delivery Destinations", title_fmt)
    ord_headers = ["Order ID", "Buyer", "Delivery Address", "Phone", "Status", "Order Date", "Store Share"]
    for col, h in enumerate(ord_headers):
        ws_ord.write(3, col, h, hdr_fmt)

    for row_idx, o in enumerate(orders, start=4):
        ws_ord.write_number(row_idx, 0, int(o["id"]), int_fmt)
        ws_ord.write_string(row_idx, 1, str(o.get("recipient") or o.get("buyer_name") or ""), cell_fmt)
        ws_ord.write_string(row_idx, 2, str(o.get("delivery_address") or ""), cell_fmt)
        ws_ord.write_string(row_idx, 3, str(o.get("recipient_phone") or ""), cell_fmt)
        ws_ord.write_string(row_idx, 4, str(o.get("status") or ""), cell_fmt)
        ws_ord.write_string(row_idx, 5, str(o.get("created_at") or ""), cell_fmt)
        ws_ord.write_number(row_idx, 6, float(o.get("store_subtotal") or 0), curr_fmt)

    if orders:
        tot_row = 4 + len(orders)
        ws_ord.write_string(tot_row, 5, "Total Revenue", hdr_fmt)
        ws_ord.write_formula(tot_row, 6, f"=SUM(G5:G{tot_row})", curr_fmt)

    ws_ord.set_column("A:A", 11)
    ws_ord.set_column("B:B", 22)
    ws_ord.set_column("C:C", 38)
    ws_ord.set_column("D:G", 18)

    wb.close()
    buf.seek(0)
    return Response(
        content=buf.getvalue(),
        media_type="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
        headers={"Content-Disposition": 'attachment; filename="store-report.xlsx"'},
    )


async def generate_qr(request: Request) -> Response:
    """Generate a crisp PNG QR code via qrcode + Pillow."""
    data = str(request.query_params.get("data") or "").strip()
    if not data:
        return JSONResponse({"ok": False, "error": "Missing data parameter"}, status_code=400)
    if len(data) > 512:
        data = data[:512]

    qr = qrcode.QRCode(version=None, error_correction=qrcode.constants.ERROR_CORRECT_M, box_size=8, border=2)
    qr.add_data(data)
    qr.make(fit=True)
    img = qr.make_image(fill_color="#0f172a", back_color="#ffffff")
    buf = io.BytesIO()
    img.save(buf, format="PNG")
    buf.seek(0)
    return Response(
        content=buf.getvalue(),
        media_type="image/png",
        headers={"Cache-Control": "public, max-age=3600"},
    )


app = Starlette(
    routes=[
        Route("/health", health, methods=["GET"]),
        Route("/api/search-rank", search_rank, methods=["POST"]),
        Route("/api/recommend", recommend, methods=["POST"]),
        Route("/api/supplier-forecast", supplier_forecast, methods=["POST"]),
        Route("/api/export-excel", export_excel, methods=["POST"]),
        Route("/api/qr", generate_qr, methods=["GET"]),
    ]
)
