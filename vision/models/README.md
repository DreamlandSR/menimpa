# Model ONNX

Folder ini berisi berkas model yang **tidak di-commit**. Unduh dengan:

```powershell
./scripts/download-models.ps1                    # model wajib (+- 265 MB)
./scripts/download-models.ps1 -IncludeOptional   # termasuk model pembanding (+ 93 MB)
./scripts/download-models.ps1 -VerifyOnly        # cek saja, tanpa mengunduh
```

Setiap berkas diverifikasi **ukuran dan SHA-256** terhadap [`models.toml`](models.toml). Berkas yang sudah
valid dilewati. Bila checksum tidak cocok, unduhan dibuang dan skrip berhenti dengan galat (tidak mencoba
memakai berkas itu). URL dikunci ke revisi/tag tertentu agar isi berkas tidak berubah diam-diam.

## Lisensi (diverifikasi 11 Desember 2026)

| Model | Berkas | Lisensi | Sumber berkas ONNX | Upstream (lisensi dicek via GitHub API) |
|---|---|---|---|---|
| `ocr_det` | `ocr/ch_PP-OCRv5_det_mobile.onnx` | Apache-2.0 | ModelScope `RapidAI/RapidOCR` tag `v3.10.0` | RapidAI/RapidOCR (Apache-2.0), PaddlePaddle/PaddleOCR (Apache-2.0) |
| `ocr_rec_latin` | `ocr/latin_PP-OCRv5_rec_mobile.onnx` | Apache-2.0 | ModelScope `RapidAI/RapidOCR` tag `v3.10.0` | sama seperti di atas |
| `lama` | `lama/lama_fp32.onnx` | Apache-2.0 | HF `Carve/LaMa-ONNX` @ `c3c0c9e` (kartu model: apache-2.0) | advimman/lama (Apache-2.0) |
| `sam_encoder` | `sam/mobile_sam_image_encoder.onnx` | Apache-2.0 (bobot) + MIT (ekspor ONNX) | HF `Acly/MobileSAM` @ `0d3b403` (kartu model: mit) | ChaoningZhang/MobileSAM (Apache-2.0), facebookresearch/segment-anything (Apache-2.0) |
| `sam_decoder` | `sam/sam_mask_decoder_multi.onnx` | Apache-2.0 (bobot) + MIT (ekspor ONNX) | HF `Acly/MobileSAM` @ `0d3b403` | sama seperti di atas |
| `lama_opencv` (opsional) | `lama/inpainting_lama_2025jan.onnx` | Apache-2.0 | HF `opencv/inpainting_lama` @ `aee6d22` (berkas LICENSE Apache-2.0) | opencv/opencv_zoo (Apache-2.0) |

Catatan:
- Checksum OCR sama dengan `default_models.yaml` di paket `rapidocr` 3.10.1 (PyPI) dan dicek ulang dengan
  mengunduh berkasnya. Checksum model Hugging Face berasal dari OID LFS di API Hugging Face.
- Model OCR PP-OCRv5 menyimpan daftar karakter di metadata ONNX (`character`), jadi tidak perlu berkas kamus.
- Semua lisensi di atas mengizinkan pemakaian, modifikasi, dan distribusi, dengan kewajiban menyertakan
  pemberitahuan lisensi. Berkas model tidak didistribusikan lewat repo ini; pengguna mengunduhnya dari sumber asli.

## Antarmuka model (dibaca dengan ONNX Runtime 1.32, CPU)

| Model | Input | Output |
|---|---|---|
| `ocr_det` | `x` float `[N, 3, H, W]` (dinamis) | peta probabilitas `[N, 1, H, W]` |
| `ocr_rec_latin` | `x` float `[N, 3, 48?, W]` | logit `[N, T, 504]` (503 karakter + blank; daftar di metadata `character`) |
| `lama`, `lama_opencv` | `image` float `[N, 3, 512, 512]`, `mask` float `[N, 1, 512, 512]` | `output` float `[N, 3, 512, 512]` |
| `sam_encoder` | `input_image` float `[H, W, 3]` (dinamis) | `image_embeddings` float `[1, 256, 64, 64]` |
| `sam_decoder` | `image_embeddings`, `point_coords [1, P, 2]`, `point_labels [1, P]`, `mask_input [1, 1, 256, 256]`, `has_mask_input [1]`, `orig_im_size [2]` | `masks` (4 kandidat, ukuran asli), `iou_predictions [N, 4]`, `low_res_masks` |

Catatan: `lama_fp32.onnx` mencetak banyak peringatan ORT "Removing initializer … not used" saat dimuat;
tidak berbahaya. Pra/pasca-proses (normalisasi, skala ke 1024 untuk SAM, dsb.) ditetapkan di tugas pemakainya
(T-13, T-16, T-27) dan diukur di T-05.
