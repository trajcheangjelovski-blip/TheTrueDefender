#!/usr/bin/env python3
"""Generate a 16:9 editorial image on a LOCAL model and print it as base64.

Pluggable so it works with whatever image generator runs on the desktop. Pick a
backend with TTD_IMAGE_BACKEND; the publish payload's `image_base64` takes the
output. If no backend is configured it exits 2 and prints nothing — the article
then publishes with the source photo or the category icon (not an error).

  TTD_IMAGE_BACKEND   comfyui | auto1111 | openai_compatible | none  (default: none)
  TTD_IMAGE_URL       base URL of the local server
                        comfyui           -> http://127.0.0.1:8188
                        auto1111          -> http://127.0.0.1:7860
                        openai_compatible -> http://127.0.0.1:PORT (OpenAI-style
                                             POST {prompt} to /v1/images/generations)
  TTD_IMAGE_MODEL     model/checkpoint name (comfyui: the .safetensors checkpoint
                      filename in models/checkpoints; openai_compatible: model name)
  TTD_IMAGE_STEPS     sampling steps (comfyui/auto1111, default 28)

Usage:  python gen_image.py "an editorial news illustration of ..."
        python gen_image.py --out img.b64 "prompt"

NOTE: Ollama is a text/LLM server and does NOT generate images — point this at a
real image model (Automatic1111 / ComfyUI / SD.Next / an OpenAI-compatible
images server), not at Ollama.
"""
import base64
import json
import os
import random
import sys
import time
import urllib.parse
import urllib.request
import uuid

WIDTH, HEIGHT = 1280, 720  # 16:9; the site crops hero/card/thumb from this


def _post(url: str, payload: dict, timeout: int = 300) -> dict:
    req = urllib.request.Request(
        url, data=json.dumps(payload).encode(), method="POST",
        headers={"Content-Type": "application/json"},
    )
    with urllib.request.urlopen(req, timeout=timeout) as resp:
        return json.loads(resp.read().decode())


def _auto1111(prompt: str) -> str:
    base = os.environ.get("TTD_IMAGE_URL", "http://127.0.0.1:7860").rstrip("/")
    steps = int(os.environ.get("TTD_IMAGE_STEPS", "28"))
    out = _post(base + "/sdapi/v1/txt2img", {
        "prompt": prompt + ", photorealistic, editorial, tasteful, no text, no logos, no watermark",
        "negative_prompt": "text, watermark, logo, caption, signature, lowres, deformed",
        "width": WIDTH, "height": HEIGHT, "steps": steps, "cfg_scale": 6.5, "sampler_name": "DPM++ 2M",
    })
    images = out.get("images") or []
    if not images:
        raise RuntimeError("auto1111 returned no image")
    return images[0]  # already base64 (PNG)


def _openai_compatible(prompt: str) -> str:
    base = os.environ.get("TTD_IMAGE_URL", "").rstrip("/")
    if not base:
        raise RuntimeError("TTD_IMAGE_URL is required for the openai_compatible backend")
    out = _post(base + "/v1/images/generations", {
        "model": os.environ.get("TTD_IMAGE_MODEL", "local"),
        "prompt": prompt + ". Photorealistic, tasteful, no text, no logos, no watermarks.",
        "size": f"{WIDTH}x{HEIGHT}", "n": 1, "response_format": "b64_json",
    })
    data = (out.get("data") or [{}])[0]
    b64 = data.get("b64_json")
    if not b64:
        raise RuntimeError("openai_compatible endpoint returned no b64_json")
    return b64


def _comfyui(prompt: str) -> str:
    """Drive a local ComfyUI server (native /prompt graph API) → base64 PNG.

    Submits a standard SDXL/SD txt2img workflow, polls /history for the run, then
    fetches the saved image from /view. No custom nodes required.
    """
    base = os.environ.get("TTD_IMAGE_URL", "http://127.0.0.1:8188").rstrip("/")
    ckpt = os.environ.get("TTD_IMAGE_MODEL", "sd_xl_base_1.0.safetensors")
    steps = int(os.environ.get("TTD_IMAGE_STEPS", "28"))
    seed = random.randint(0, 2**31 - 1)
    positive = prompt + ", photorealistic, editorial, tasteful, high detail, no text, no logos, no watermark"
    negative = "text, watermark, logo, caption, signature, lowres, blurry, deformed, extra limbs, bad anatomy"
    workflow = {
        "4": {"class_type": "CheckpointLoaderSimple", "inputs": {"ckpt_name": ckpt}},
        "5": {"class_type": "EmptyLatentImage", "inputs": {"width": WIDTH, "height": HEIGHT, "batch_size": 1}},
        "6": {"class_type": "CLIPTextEncode", "inputs": {"text": positive, "clip": ["4", 1]}},
        "7": {"class_type": "CLIPTextEncode", "inputs": {"text": negative, "clip": ["4", 1]}},
        "3": {"class_type": "KSampler", "inputs": {
            "seed": seed, "steps": steps, "cfg": 6.5, "sampler_name": "dpmpp_2m",
            "scheduler": "karras", "denoise": 1.0,
            "model": ["4", 0], "positive": ["6", 0], "negative": ["7", 0], "latent_image": ["5", 0]}},
        "8": {"class_type": "VAEDecode", "inputs": {"samples": ["3", 0], "vae": ["4", 2]}},
        "9": {"class_type": "SaveImage", "inputs": {"filename_prefix": "ttd", "images": ["8", 0]}},
    }
    resp = _post(base + "/prompt", {"prompt": workflow, "client_id": uuid.uuid4().hex})
    prompt_id = resp.get("prompt_id")
    if not prompt_id:
        raise RuntimeError(f"ComfyUI rejected the prompt: {resp}")
    deadline = time.time() + 600
    while time.time() < deadline:
        time.sleep(2)
        try:
            with urllib.request.urlopen(base + "/history/" + prompt_id, timeout=30) as r:
                entry = json.loads(r.read().decode()).get(prompt_id)
        except Exception:
            continue
        if not entry:
            continue
        status = (entry.get("status") or {})
        if status.get("status_str") == "error":
            raise RuntimeError(f"ComfyUI reported an error: {status}")
        for node_out in (entry.get("outputs") or {}).values():
            for img in node_out.get("images", []):
                q = urllib.parse.urlencode({
                    "filename": img["filename"],
                    "subfolder": img.get("subfolder", ""),
                    "type": img.get("type", "output"),
                })
                with urllib.request.urlopen(base + "/view?" + q, timeout=120) as r:
                    return base64.b64encode(r.read()).decode()
    raise RuntimeError("ComfyUI timed out waiting for the image")


def main() -> int:
    args = [a for a in sys.argv[1:] if a != "--out" and not a.startswith("TTD_")]
    out_file = None
    if "--out" in sys.argv:
        out_file = sys.argv[sys.argv.index("--out") + 1]
        args = [a for a in args if a != out_file]
    if not args:
        sys.exit("Usage: gen_image.py [--out file] \"<prompt>\"")
    prompt = args[0]

    backend = os.environ.get("TTD_IMAGE_BACKEND", "none").lower()
    try:
        if backend == "comfyui":
            b64 = _comfyui(prompt)
        elif backend == "auto1111":
            b64 = _auto1111(prompt)
        elif backend == "openai_compatible":
            b64 = _openai_compatible(prompt)
        else:
            sys.stderr.write("TTD_IMAGE_BACKEND not set to a real backend — skipping image.\n")
            return 2
    except Exception as e:  # noqa: BLE001 - surface any backend failure, keep going without an image
        sys.stderr.write(f"image generation failed ({backend}): {e}\n")
        return 2

    # Validate it decodes before handing it on.
    try:
        base64.b64decode(b64, validate=True)
    except Exception:
        sys.stderr.write("backend returned data that is not valid base64\n")
        return 2

    if out_file:
        with open(out_file, "w", encoding="utf-8") as fh:
            fh.write(b64)
    else:
        sys.stdout.write(b64)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
