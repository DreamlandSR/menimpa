# Set uji kualitas (US-24, T-18)

`manifest.json` mendaftar gambar uji untuk benchmark (`vision/qa/run_benchmark.py`), 8 kategori PRD §US-24:
latar polos, foto, teks bergaris tepi, teks miring/perspektif, latar bertekstur, teks di atas wajah,
resolusi rendah, JPEG berkualitas rendah.

| Sumber | Folder | Di-commit? | Lisensi |
|---|---|---|---|
| `generated`: dibuat skrip `vision/qa/make_qa_set.py` (seed tetap) | `generated/` | tidak; dibuat ulang, SHA-256 di manifest | CC0-1.0 |
| `local`: foto asli milik sendiri | `local/` | **tidak** (lokal saja) | milik pengguna |

Setiap gambar `generated` **berkunci**: `*.clean.png` = latar tanpa teks, `*.text.png` = masker piksel teks
sebenarnya (termasuk garis tepi & bayangan). Benchmark memakainya untuk mengukur hasil hapus secara objektif.
Font untuk teks diunduh dari commit google/fonts yang dipatok (OFL-1.1/Apache-2.0, diverifikasi SHA-256) ke
`vision/qa/cache/`; font tidak di-commit.

## Pemakaian

```powershell
uv run --directory vision python qa/make_qa_set.py           # buat gambar + kunci, tulis manifest
uv run --directory vision python qa/make_qa_set.py --check   # bandingkan SHA-256 dengan manifest
uv run --directory vision python qa/run_benchmark.py --version 0.2.0 --reps 3
```

## Menambah foto lokal

1. Simpan foto di `qa-set/local/` dengan nama sesuai entri `local` di manifest (mis. `local/foto-1.jpg`).
2. Isi `lines` entri itu dengan teks per baris: `[{"text": "BARIS ATAS"}, {"text": "BARIS BAWAH"}]`.
   Tanpa poligon, K5 dicocokkan lewat kemiripan teks.
3. Jangan commit foto: hanya gambar yang lisensinya jelas boleh masuk repo, dan foto pribadi bisa
   memuat data pribadi. Templat meme berhak cipta yang tidak jelas tidak boleh dipakai sebagai gambar yang di-commit.
