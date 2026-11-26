#!/usr/bin/env python3
"""Pone o actualiza claves de un .env sin romper valores con caracteres especiales (#, $, comillas, espacios, \\).

Uso:  poner_env.py ARCHIVO CLAVE VALOR [--solo-si-vacia]
      poner_env.py ARCHIVO --importar ORIGEN CLAVE [CLAVE…]   (copia esas claves de otro .env si ahí tienen valor y aquí están vacías)
Los valores van como argumento o en la variable VALOR_ENV (para no verlos en la lista de procesos si son secretos).
Con --solo-si-vacia no toca una clave que ya tenga valor.
"""

from __future__ import annotations

import os
import re
import sys
from pathlib import Path

SEGURO = re.compile(r"[A-Za-z0-9_./:@,+=-]*")


def formatear(valor: str) -> str:
    """Sin comillas si es seguro; con comillas simples (literales en dotenv) si se puede; si no, dobles con escapes."""
    if SEGURO.fullmatch(valor):
        return valor
    if "'" not in valor and "\n" not in valor:
        return f"'{valor}'"
    return '"' + valor.replace("\\", "\\\\").replace('"', '\\"').replace("\n", "\\n") + '"'


def poner(texto: str, clave: str, valor: str, solo_si_vacia: bool = False) -> str:
    if not re.fullmatch(r"[A-Z][A-Z0-9_]*", clave):
        raise ValueError(f"Clave no válida: {clave}")
    linea = f"{clave}={formatear(valor)}"
    patron = re.compile(rf"^{re.escape(clave)}=(.*)$", re.M)
    existente = patron.search(texto)
    if existente:
        if solo_si_vacia and existente.group(1).strip().strip("\"'") != "":
            return texto
        return patron.sub(lambda _: linea, texto, count=1)
    return texto.rstrip("\n") + ("\n" if texto else "") + linea + "\n"


def leer(texto: str, clave: str) -> str:
    """Valor de una clave de un .env (sin comillas), o cadena vacía."""
    m = re.search(rf"^{re.escape(clave)}=(.*)$", texto, re.M)
    if not m:
        return ""
    valor = m.group(1).strip()
    if len(valor) >= 2 and valor[0] == valor[-1] == "'":
        return valor[1:-1]
    if len(valor) >= 2 and valor[0] == valor[-1] == '"':
        return re.sub(r"\\(.)", lambda c: {"n": "\n"}.get(c.group(1), c.group(1)), valor[1:-1])
    return valor


def importar(texto: str, origen: str, claves: list[str]) -> str:
    for clave in claves:
        valor = leer(origen, clave)
        if valor:
            texto = poner(texto, clave, valor, solo_si_vacia=True)
    return texto


def principal(argv: list[str]) -> int:
    if "--importar" in argv:
        i = argv.index("--importar")
        if i != 1 or len(argv) < 4:
            print(__doc__, file=sys.stderr)
            return 2
        archivo, origen = Path(argv[0]), Path(argv[2])
        texto = archivo.read_text() if archivo.exists() else ""
        archivo.write_text(importar(texto, origen.read_text(), argv[3:]))
        return 0
    args = [a for a in argv if a != "--solo-si-vacia"]
    solo = "--solo-si-vacia" in argv
    if len(args) not in (2, 3):
        print(__doc__, file=sys.stderr)
        return 2
    archivo = Path(args[0])
    valor = args[2] if len(args) == 3 else os.environ.get("VALOR_ENV")
    if valor is None:
        print("Falta el valor (argumento o VALOR_ENV).", file=sys.stderr)
        return 2
    texto = archivo.read_text() if archivo.exists() else ""
    archivo.write_text(poner(texto, args[1], valor, solo))
    return 0


if __name__ == "__main__":
    sys.exit(principal(sys.argv[1:]))
