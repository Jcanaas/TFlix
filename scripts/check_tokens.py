#!/usr/bin/env python3
"""Regla determinista del sistema de diseño: sin colores ni medidas literales fuera del archivo de tokens.

Falla (código 1) si encuentra, en .svelte/.vue/.css/.scss/.tsx/.jsx/.html:
  hex    colores hexadecimales            rgb    rgb()/rgba()/hsl()/hsla() con números
  radius border-radius con px/rem/em       spacing padding/margin/gap con px/rem/em (0 y 1px están permitidos)
Los archivos de tokens (marca «design:source tokens=…» de DESIGN.md, o --tokens) quedan fuera.
Excepciones: design-exceptions.json = [{"file": "glob", "rule": "hex|rgb|radius|spacing|*", "max": N, "motivo": "...", "hasta": "AAAA-MM-DD"}]
  «max» fija cuántas violaciones se toleran (deuda histórica): una nueva por encima del tope FALLA. Caducadas, ya no valen.
Uso:  python check_tokens.py [--root .] [--tokens a.css,b.css] [--list]
"""
from __future__ import annotations

import argparse
import fnmatch
import json
import re
import sys
from collections import Counter
from datetime import date
from pathlib import Path

EXT = {".svelte", ".vue", ".css", ".scss", ".tsx", ".jsx", ".html"}
SKIP = {"node_modules", "dist", "build", ".git", ".venv", "venv", "__pycache__", "target", ".svelte-kit", ".next", "vendor", "graphify-out"}
HEX = re.compile(r"(?<![\w&/])#(?:[0-9a-fA-F]{8}|[0-9a-fA-F]{6}|[0-9a-fA-F]{3,4})(?![\w-])")
RGB = re.compile(r"\b(?:rgba?|hsla?)\(\s*[\d.]")
MEDIDA = re.compile(r"(?<![\w-])(\d*\.?\d+)(px|rem|em)\b")
PROP = {"radius": re.compile(r"\bborder(?:-[a-z]+)*-radius\s*:\s*([^;}]+)"), "spacing": re.compile(r"(?<![\w-])(?:padding|margin|gap|row-gap|column-gap)(?:-[a-z]+)?\s*:\s*([^;}]+)")}


def _quitar_var(valor: str) -> str:
    return re.sub(r"var\([^)]*\)|calc\([^)]*var\([^)]*\)[^)]*\)", "", valor)


def violaciones_de_linea(linea: str) -> list[tuple[str, str]]:
    t = re.sub(r"/\*.*?\*/", "", linea)
    if t.lstrip().startswith(("//", "*", "<!--")):
        return []
    out = []
    if not t.rstrip().endswith("{") and HEX.search(t):
        out.append(("hex", HEX.search(t).group(0)))
    if RGB.search(t):
        out.append(("rgb", RGB.search(t).group(0)))
    for regla, rx in PROP.items():
        m = rx.search(t)
        if m:
            for num, _u in MEDIDA.findall(_quitar_var(m.group(1))):
                if float(num) not in (0.0, 1.0) or (regla == "radius" and float(num) != 0.0):
                    out.append((regla, m.group(0).strip()))
                    break
    return out


def fuentes_tokens(root: Path, extra: str) -> set[str]:
    rutas = {x.strip() for x in extra.split(",") if x.strip()}
    d = root / "DESIGN.md"
    if d.is_file():
        m = re.search(r"design:source\s+tokens=(\S+)", d.read_text(encoding="utf-8"))
        if m:
            rutas.add(m.group(1))
    return {Path(r).as_posix() for r in rutas}


def escanear(root: Path, tokens: set[str]) -> list[tuple[str, int, str, str]]:
    res = []
    for f in sorted(root.rglob("*")):
        if not f.is_file() or f.suffix not in EXT or any(p in SKIP or (p.startswith(".") and p != ".") for p in f.relative_to(root).parts[:-1]):
            continue
        rel = f.relative_to(root).as_posix()
        if rel in tokens:
            continue
        try:
            lineas = f.read_text(encoding="utf-8", errors="replace").splitlines()
        except OSError:
            continue
        for n, l in enumerate(lineas, 1):
            for regla, frag in violaciones_de_linea(l):
                res.append((rel, n, regla, frag))
    return res


def aplicar_excepciones(res, excepciones, hoy: date):
    """Devuelve (violaciones que fallan, avisos). Una excepción con «max» tolera hasta N de esa regla en ese archivo."""
    vigentes, avisos = [], []
    for e in excepciones:
        try:
            if e.get("hasta") and date.fromisoformat(e["hasta"]) < hoy:
                avisos.append(f"excepción caducada ({e['hasta']}): {e.get('file')} [{e.get('rule', '*')}]")
                continue
        except ValueError:
            avisos.append(f"fecha no válida en la excepción de {e.get('file')}")
            continue
        vigentes.append(e)
    cuenta = Counter()
    fallan = []
    for rel, n, regla, frag in res:
        cubierta = False
        for i, e in enumerate(vigentes):
            if fnmatch.fnmatch(rel, e.get("file", "")) and e.get("rule", "*") in ("*", regla):
                cuenta[(i, rel, regla)] += 1
                if "max" not in e or cuenta[(i, rel, regla)] <= int(e["max"]):
                    cubierta = True
                    break
        if not cubierta:
            fallan.append((rel, n, regla, frag))
    return fallan, avisos


def main(argv=None) -> int:
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    ap.add_argument("--root", default=".")
    ap.add_argument("--tokens", default="")
    ap.add_argument("--list", action="store_true", help="lista todas las violaciones, también las toleradas")
    a = ap.parse_args(argv)
    root = Path(a.root).resolve()
    res = escanear(root, fuentes_tokens(root, a.tokens))
    ex_f = root / "design-exceptions.json"
    excepciones = json.loads(ex_f.read_text(encoding="utf-8")) if ex_f.is_file() else []
    fallan, avisos = aplicar_excepciones(res, excepciones, date.today())
    for av in avisos:
        print(f"AVISO: {av}")
    for rel, n, regla, frag in (res if a.list else fallan):
        print(f"{rel}:{n} [{regla}] {frag}")
    por_regla = Counter(r for _, _, r, _ in res)
    print(f"check_tokens: {len(fallan)} violación(es) nueva(s) · {len(res)} en total ({', '.join(f'{k}={v}' for k, v in sorted(por_regla.items())) or 'ninguna'}) · {len(res) - len(fallan)} toleradas por excepciones")
    return 1 if fallan else 0


if __name__ == "__main__":
    sys.exit(main())
