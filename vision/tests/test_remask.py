"""Hapus ulang (T-17): hanya kelompok di dekat piksel yang berubah diisi ulang, piksel yang dikeluarkan dari
masker dipulihkan, dan di luar keduanya hasil komposit tidak berubah sama sekali."""

from __future__ import annotations

import base64
import io
import json

import cv2
import numpy as np
import pytest
from fastapi.testclient import TestClient
from PIL import Image

from menimpa_vision.core.inpaint import TOUCH, changes, composite, inpaint, restore_masks
from menimpa_vision.main import create_app
from tests.conftest import TEST_TOKEN, make_settings
from tests.test_inpaint import FakeLama

AUTH = {"X-Vision-Token": TEST_TOKEN}
W, H = 600, 300


def _scene() -> tuple[np.ndarray, np.ndarray]:
    """Dua pita berjauhan (atas & bawah) di atas latar bergradien."""
    rgb = np.zeros((H, W, 3), np.uint8)
    rgb[..., 0] = np.linspace(20, 220, W, dtype=np.uint8)[None, :]
    rgb[..., 1] = 90
    rgb[..., 2] = np.linspace(200, 40, H, dtype=np.uint8)[:, None]
    mask = np.zeros((H, W), np.uint8)
    mask[20:50, 40:300] = 255
    mask[230:260, 260:560] = 255
    return rgb, mask


def _png(arr: np.ndarray) -> bytes:
    buf = io.BytesIO()
    Image.fromarray(arr).save(buf, format="PNG")
    return buf.getvalue()


def _decode(b64: str, mode: str) -> np.ndarray:
    return np.asarray(Image.open(io.BytesIO(base64.b64decode(b64))).convert(mode))


def _client() -> TestClient:
    app = create_app(make_settings())
    app.state.models._loaders["lama"] = FakeLama
    return TestClient(app)


def test_changes_split_added_and_removed() -> None:
    old = np.zeros((10, 10), np.uint8)
    old[2:5, 2:5] = 255
    new = old.copy()
    new[2, 2] = 0
    new[8, 8] = 7  # > 0 = masker
    added, removed = changes(new, old)
    assert added.sum() == 1 and added[8, 8]
    assert removed.sum() == 1 and removed[2, 2]


def test_only_refills_groups_near_changes() -> None:
    rgb, old = _scene()
    new = old.copy()
    new[50:60, 100:140] = 255  # kuas Tambah menempel pada pita atas
    added, removed = changes(new, old)
    res = inpaint(rgb, new, "cv_ns", only=added | removed)
    assert len(res.patches) == 1
    p = res.patches[0]
    assert p.y < 100  # hanya pita atas; pita bawah tidak disentuh
    assert p.pixels == int((new[:100] > 0).sum())


def test_far_change_does_not_touch_other_groups() -> None:
    rgb, old = _scene()
    new = old.copy()
    new[140:150, 20:30] = 255  # titik terpisah, jauh dari kedua pita
    added, _ = changes(new, old)
    res = inpaint(rgb, new, "flat", only=added)
    assert [(p.x, p.y) for p in res.patches] == [(18, 138)]


def test_change_within_touch_distance_refills_neighbour() -> None:
    rgb, old = _scene()
    new = old.copy()
    new[50 + TOUCH - 1, 60] = 255  # piksel baru terpisah tetapi dekat pita atas → digabung kelompoknya
    added, _ = changes(new, old)
    res = inpaint(rgb, new, "flat", only=added)
    assert len(res.patches) == 1 and res.patches[0].y < 100


def test_restore_masks_cover_removed_pixels_plus_feather() -> None:
    _, old = _scene()
    new = old.copy()
    new[20:50, 40:100] = 0  # kuas Kurangi: ujung kiri pita atas dikeluarkan
    restores = restore_masks(new, old, feather=2)
    assert len(restores) == 1
    r = restores[0]
    full = np.zeros_like(old)
    full[r.y : r.y + r.mask.shape[0], r.x : r.x + r.mask.shape[1]] = r.mask
    _, removed = changes(new, old)
    assert (full[removed] == 255).all()  # semua piksel yang dikurangi dipulihkan
    assert not (full[new > 0]).any()  # tidak masuk ke masker baru (diisi ulang di atasnya)
    ring = cv2.dilate(removed.astype(np.uint8), cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (7, 7))) > 0
    assert not full[~ring].any()  # paling jauh feather + 1 px
    assert r.pixels == int((full > 0).sum())


def test_no_change_means_nothing_to_do() -> None:
    rgb, old = _scene()
    added, removed = changes(old, old)
    assert inpaint(rgb, old, "cv_ns", only=added | removed).patches == []
    assert restore_masks(old, old) == []


def _simulate(rgb: np.ndarray, old: np.ndarray, new: np.ndarray) -> np.ndarray:
    """Komposit seperti editor: patch lama, lalu pulihkan (gambar asli), lalu patch baru."""
    first = composite(rgb, inpaint(rgb, old, "flat", color="#00ff00").patches)
    added, removed = changes(new, old)
    out = first.astype(np.float32)
    for r in restore_masks(new, old, 2):
        h, w = r.mask.shape
        a = (r.mask > 0)[..., None]
        region = out[r.y : r.y + h, r.x : r.x + w]
        region[:] = np.where(a, rgb[r.y : r.y + h, r.x : r.x + w], region)
    second = inpaint(rgb, new, "flat", color="#ff0000", only=added | removed).patches
    return composite(np.clip(out, 0, 255).astype(np.uint8), second)


def test_remask_composite_changes_only_affected_groups() -> None:
    rgb, old = _scene()
    new = old.copy()
    new[20:50, 40:100] = 0  # Kurangi di pita atas
    new[262:270, 300:400] = 255  # Tambah di pita bawah
    before = composite(rgb, inpaint(rgb, old, "flat", color="#00ff00").patches)
    after = _simulate(rgb, old, new)
    # Piksel yang dikeluarkan kembali ke asli; sisa pita atas & seluruh pita bawah = isi baru (merah).
    # (kecuali tepi lembut 2 px patch baru yang memang menumpang di sampingnya).
    _, removed = changes(new, old)
    edge = cv2.dilate((new > 0).astype(np.uint8), np.ones((5, 5), np.uint8)) > 0
    assert np.array_equal(after[removed & ~edge], rgb[removed & ~edge])
    assert (after[new > 0] == (255, 0, 0)).all()
    # Di luar masker lama + baru (+ feather) tidak ada yang berubah dibanding hasil sebelumnya.
    touched = cv2.dilate(((old > 0) | (new > 0)).astype(np.uint8), np.ones((7, 7), np.uint8)) > 0
    assert np.array_equal(after[~touched], before[~touched])


def test_remask_untouched_group_keeps_old_patch() -> None:
    rgb, old = _scene()
    new = old.copy()
    new[262:270, 300:400] = 255  # hanya pita bawah berubah
    after = _simulate(rgb, old, new)
    assert (after[20:50, 40:300] == (0, 255, 0)).all()  # pita atas tetap isi lama


# ------------------------------------------------------------------ endpoint


def _post(
    client: TestClient,
    rgb: np.ndarray,
    mask: np.ndarray,
    previous: list[np.ndarray],
    params: dict[str, object],
):
    files = [
        ("image", ("i.png", _png(rgb), "image/png")),
        ("mask", ("m.png", _png(mask), "image/png")),
        *[("previous", (f"p{i}.png", _png(p), "image/png")) for i, p in enumerate(previous)],
    ]
    return client.post("/v1/inpaint", headers=AUTH, files=files, data={"params": json.dumps(params)})


def test_endpoint_remask_returns_patches_restores_and_counts() -> None:
    rgb, old = _scene()
    top, bottom = old.copy(), old.copy()
    top[200:] = 0
    bottom[:200] = 0
    new = old.copy()
    new[20:50, 40:100] = 0
    res = _post(_client(), rgb, new, [top, bottom], {"method": "cv_ns"})  # gabungan 2 masker sebelumnya
    assert res.status_code == 200
    data = res.json()
    assert data["changed"] == {"added": 0, "removed": 30 * 60}
    assert len(data["patches"]) == 1 and data["patches"][0]["y"] < 100
    assert len(data["restores"]) == 1
    r = data["restores"][0]
    m = _decode(r["png"], "L")
    assert m.shape == (r["height"], r["width"])
    assert set(np.unique(m)) <= {0, 255}
    assert r["pixels"] == int((m > 0).sum())


def test_endpoint_without_previous_has_no_restore_fields() -> None:
    rgb, old = _scene()
    data = _post(_client(), rgb, old, [], {"method": "flat"}).json()
    assert "restores" not in data and "changed" not in data
    assert len(data["patches"]) == 2


def test_endpoint_remask_lama_selects_same_groups() -> None:
    rgb, old = _scene()
    new = old.copy()
    new[262:270, 300:400] = 255
    fast = _post(_client(), rgb, new, [old], {"method": "cv_ns"}).json()
    lama = _post(_client(), rgb, new, [old], {"method": "lama"}).json()
    key = [(p["x"], p["y"], p["width"], p["height"]) for p in fast["patches"]]
    assert key == [(p["x"], p["y"], p["width"], p["height"]) for p in lama["patches"]]
    assert len(key) == 1 and key[0][1] > 200


def test_endpoint_rejects_previous_size_mismatch() -> None:
    rgb, old = _scene()
    res = _post(_client(), rgb, old, [np.zeros((10, 10), np.uint8)], {"method": "cv_ns"})
    assert res.status_code == 422
    assert res.json()["error"]["code"] == "invalid_params"


# ------------------------------------------------------------------ /v1/mask/union


def test_union_endpoint_merges_masks() -> None:
    a = np.zeros((40, 50), np.uint8)
    b = np.zeros((40, 50), np.uint8)
    a[0:10, 0:10] = 255
    b[5:15, 5:15] = 3  # > 0 = masker
    files = [("masks", ("a.png", _png(a), "image/png")), ("masks", ("b.png", _png(b), "image/png"))]
    res = _client().post("/v1/mask/union", headers=AUTH, files=files)
    assert res.status_code == 200
    out = np.asarray(Image.open(io.BytesIO(res.content)).convert("L"))
    expected = ((a > 0) | (b > 0)).astype(np.uint8) * 255
    assert np.array_equal(out, expected)
    assert json.loads(res.headers["X-Result"]) == {
        "width": 50,
        "height": 40,
        "pixels": int((expected > 0).sum()),
    }


@pytest.mark.parametrize("second", [np.zeros((10, 10), np.uint8), None])
def test_union_endpoint_rejects_bad_input(second: np.ndarray | None) -> None:
    a = np.zeros((40, 50), np.uint8)
    files = [("masks", ("a.png", _png(a), "image/png"))]
    files.append(("masks", ("b.png", _png(second) if second is not None else b"rusak", "image/png")))
    res = _client().post("/v1/mask/union", headers=AUTH, files=files)
    assert res.status_code == 422
    assert res.json()["error"]["code"] == ("invalid_params" if second is not None else "corrupt_image")


def test_union_endpoint_requires_token() -> None:
    assert _client().post("/v1/mask/union", files=[("masks", ("a", b"x"))]).status_code == 401
