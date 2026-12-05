#!/usr/bin/env python3
"""
Detecta rostos e gera a "assinatura" (embedding) de cada um, para o Kena
achar a mesma criança em várias fotos. Roda só no nosso servidor: as fotos
das crianças nunca saem do Kena.

Uso: depois de carregar o modelo responde {"ready": true}; então recebe
caminhos de imagem, um por linha, no stdin (opcional: TAB + caminho de um
JPEG a gravar com a imagem já girada), e responde uma linha JSON por imagem:

  {"path": "...", "width": 6000, "height": 4000,
   "faces": [{"box": [x, y, w, h], "score": 0.83, "sharpness": 142.3, "embedding": "<base64 float32 x512>"}]}

Linha "@sharp<TAB>caminho<TAB>[[x,y,w,h],...]" só mede a nitidez de caixas já conhecidas
(backfill, sem reconhecer de novo) e responde {"path": "...", "sharpness": [142.3, null, ...]}.

`box` vem em fração da imagem (0 a 1), já com a orientação EXIF aplicada.
Erro de leitura vira {"path": "...", "error": "..."} e o lote continua.
"""

import base64
import json
import os
import sys

import numpy as np
from PIL import Image, ImageOps

try:
    from pillow_heif import register_heif_opener

    register_heif_opener()
except ImportError:  # sem HEIC, o resto funciona
    pass

# Lado maior da imagem entregue ao detector. Foto de palco tem rosto pequeno:
# reduzir demais perde as crianças do fundo.
MAX_SIDE = int(os.environ.get("KENA_FACES_MAX_SIDE", "2400"))
DET_SIZE = int(os.environ.get("KENA_FACES_DET_SIZE", "1280"))
MIN_SCORE = float(os.environ.get("KENA_FACES_MIN_SCORE", "0.5"))
# Rosto com menos que isso (em pixels, na imagem reduzida) não dá assinatura confiável.
MIN_FACE_PX = int(os.environ.get("KENA_FACES_MIN_PX", "28"))


def load_model():
    from insightface.app import FaceAnalysis

    root = os.environ.get("KENA_FACES_MODELS", os.path.expanduser("~/.insightface"))
    app = FaceAnalysis(
        name="buffalo_l",
        root=root,
        allowed_modules=["detection", "recognition"],
        providers=["CPUExecutionProvider"],
    )
    app.prepare(ctx_id=-1, det_size=(DET_SIZE, DET_SIZE), det_thresh=MIN_SCORE)
    return app


def read_image(path):
    img = Image.open(path)
    img = ImageOps.exif_transpose(img).convert("RGB")
    width, height = img.size
    scale = min(1.0, MAX_SIDE / max(width, height))
    if scale < 1.0:
        img = img.resize((round(width * scale), round(height * scale)), Image.LANCZOS)
    # InsightFace espera BGR.
    return np.asarray(img)[:, :, ::-1].copy(), width, height


def face_sharpness(bgr, box):
    """
    Nitidez do recorte do rosto: variância do laplaciano num cinza de 64x64.
    O tamanho fixo tira o efeito do tamanho do rosto (quem cuida disso é a área);
    sobra o foco. Rosto desfocado fica perto de 0; rosto nítido, centenas.
    """
    h, w = bgr.shape[:2]
    x, y, bw, bh = box
    x1, y1 = max(0, int(x * w)), max(0, int(y * h))
    x2, y2 = min(w, int((x + bw) * w)), min(h, int((y + bh) * h))
    if x2 - x1 < 4 or y2 - y1 < 4:
        return None
    crop = bgr[y1:y2, x1:x2].astype(np.float32)
    gray = 0.114 * crop[:, :, 0] + 0.587 * crop[:, :, 1] + 0.299 * crop[:, :, 2]
    small = np.asarray(
        Image.fromarray(gray.clip(0, 255).astype(np.uint8)).resize((64, 64), Image.LANCZOS),
        dtype=np.float32,
    )
    lap = (
        -4.0 * small[1:-1, 1:-1]
        + small[:-2, 1:-1]
        + small[2:, 1:-1]
        + small[1:-1, :-2]
        + small[1:-1, 2:]
    )
    return round(float(lap.var()), 2)


def analyse_sharpness(path, boxes):
    """Só mede a nitidez de rostos já achados (caixas em fração da imagem), sem reconhecer nada."""
    bgr, _, _ = read_image(path)
    return {"path": path, "sharpness": [face_sharpness(bgr, b) for b in boxes]}


def analyse(app, path, jpeg_out=None):
    bgr, width, height = read_image(path)
    if jpeg_out:
        # Cópia em JPEG já girada (a referência pode vir em HEIC, que o PHP não abre).
        rgb = Image.fromarray(bgr[:, :, ::-1])
        rgb.thumbnail((1600, 1600))
        rgb.save(jpeg_out, "JPEG", quality=90)
    h, w = bgr.shape[:2]
    faces = []
    for face in app.get(bgr):
        x1, y1, x2, y2 = [float(v) for v in face.bbox]
        x1, y1 = max(0.0, x1), max(0.0, y1)
        x2, y2 = min(float(w), x2), min(float(h), y2)
        if min(x2 - x1, y2 - y1) < MIN_FACE_PX or face.normed_embedding is None:
            continue
        emb = np.asarray(face.normed_embedding, dtype=np.float32)
        faces.append(
            {
                "box": [round(x1 / w, 5), round(y1 / h, 5), round((x2 - x1) / w, 5), round((y2 - y1) / h, 5)],
                "score": round(float(face.det_score), 4),
                "sharpness": face_sharpness(bgr, [x1 / w, y1 / h, (x2 - x1) / w, (y2 - y1) / h]),
                "embedding": base64.b64encode(emb.tobytes()).decode("ascii"),
            }
        )
    return {"path": path, "width": width, "height": height, "faces": faces}


def main():
    # A biblioteca imprime avisos no stdout; o stdout real fica só com o JSON.
    out_stream = sys.stdout
    sys.stdout = sys.stderr

    app = load_model()
    out_stream.write(json.dumps({"ready": True}) + "\n")
    out_stream.flush()

    for line in sys.stdin:
        line = line.rstrip("\n")
        if not line.strip():
            continue
        if line.startswith("@sharp\t"):
            _, path, boxes = line.split("\t", 2)
            try:
                out = analyse_sharpness(path, json.loads(boxes))
            except Exception as e:  # noqa: BLE001
                out = {"path": path, "error": str(e)[:300]}
            out_stream.write(json.dumps(out) + "\n")
            out_stream.flush()
            continue
        path, _, jpeg_out = line.partition("\t")
        try:
            out = analyse(app, path, jpeg_out or None)
        except Exception as e:  # noqa: BLE001 - uma foto ruim não derruba o lote
            out = {"path": path, "error": str(e)[:300]}
        out_stream.write(json.dumps(out) + "\n")
        out_stream.flush()


if __name__ == "__main__":
    main()
