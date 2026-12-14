# ProStock Python Intelligence Microservice

Lightweight Starlette + Uvicorn microservice providing enhanced Python features for ProStock:
- **Semantic Product Search (`/api/search-rank`)**: TF-IDF + character n-gram cosine similarity ranking (with typo tolerance).
- **Frequently Bought Together (`/api/recommend`)**: Co-purchase basket association and category recommendations for Buyers.
- **Demand & Restock Forecasting (`/api/supplier-forecast`)**: 30-day sales velocity, linear trend slope (`scipy.stats.linregress`), stockout countdown, and reorder quantities for Suppliers.
- **Styled Excel Workbook Export (`/api/export-excel`)**: Multi-sheet `.xlsx` export with native Excel charts and `SUM` formulas via `xlsxwriter`.
- **QR Code Generator (`/api/qr`)**: Crisp PNG QR codes for products and order slips via `qrcode` + `pillow`.

## Run Locally
```powershell
cd "c:\Inventory Management System\python_service"
python -m uvicorn app:app --host 127.0.0.1 --port 5000
```
Or double-click `start-python-service.bat` from the project root.

## Deploy Free (Render / Vercel / Docker)
- **Render (Free Web Service)**:
  - Root Directory: `python_service`
  - Build Command: `pip install -r requirements.txt`
  - Start Command: `uvicorn app:app --host 0.0.0.0 --port $PORT`
  - Set `PYTHON_SERVICE_URL` in your PHP host (or `config/ai-secrets.php` as `'python_service_url' => 'https://your-service.onrender.com'`).
