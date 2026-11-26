#!/usr/bin/env python3
"""Prepara tus datos locales para llevarlos al servidor: una copia coherente de la base y las imágenes de perfil que siguen en uso.

Uso:  preparar_datos.py SALIDA.tar.gz [--backend RUTA] [--excluir correo,correo…]

- La base se copia con la API de copia de SQLite (coherente aunque la app esté en marcha).
- Se vacían sesiones, caché y colas: no tienen sentido en otro servidor.
- «--excluir» borra esas cuentas (y todo lo suyo, en cascada) antes de empaquetar; así no viajan, por ejemplo, las cuentas de prueba.
- Solo viajan las fotos y banners de las cuentas que quedan.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import sqlite3
import sys
import tarfile
import tempfile
from pathlib import Path

LIMPIAR = ("sessions", "cache", "cache_locks", "jobs", "job_batches", "failed_jobs", "password_reset_tokens")


def sha256(ruta: Path) -> str:
    return hashlib.sha256(ruta.read_bytes()).hexdigest()


def preparar(backend: Path, salida: Path, excluir: list[str]) -> dict:
    origen = backend / "database" / "database.sqlite"
    if not origen.is_file():
        raise SystemExit(f"No existe la base de datos: {origen}")
    with tempfile.TemporaryDirectory() as carpeta:
        copia = Path(carpeta) / "database.sqlite"
        with sqlite3.connect(f"file:{origen}?mode=ro", uri=True) as a, sqlite3.connect(copia) as b:
            a.backup(b)
        base = sqlite3.connect(copia)
        try:
            base.execute("PRAGMA foreign_keys = ON")   # para que borrar una cuenta se lleve sus reseñas, listas, avisos…
            tablas = {f[0] for f in base.execute("SELECT name FROM sqlite_master WHERE type='table'")}
            borradas = 0
            for correo in excluir:
                borradas += base.execute("DELETE FROM users WHERE lower(email) = lower(?)", (correo.strip(),)).rowcount
            for tabla in LIMPIAR:
                if tabla in tablas:
                    base.execute(f'DELETE FROM "{tabla}"')
            base.commit()
            if base.execute("PRAGMA integrity_check").fetchone()[0] != "ok" or base.execute("PRAGMA foreign_key_check").fetchall():
                raise SystemExit("La copia no pasa las comprobaciones de integridad.")
            base.execute("VACUUM")
            usuarios = base.execute("SELECT id, name, email, rol FROM users ORDER BY id").fetchall()
            imagenes = sorted({Path(ruta).name for fila in base.execute("SELECT avatar, banner FROM users") for ruta in fila if ruta})
        finally:
            base.close()
        fuente = backend / "storage" / "app" / "private" / "perfiles"
        presentes = [n for n in imagenes if (fuente / n).is_file()]
        manifiesto = {"usuarios": len(usuarios), "excluidos": borradas, "imagenes": len(presentes), "ficheros": {"database.sqlite": sha256(copia), **{f"perfiles/{n}": sha256(fuente / n) for n in presentes}}}
        salida.parent.mkdir(parents=True, exist_ok=True)
        with tarfile.open(salida, "w:gz") as tar:
            tar.add(copia, arcname="datos/database.sqlite")
            for n in presentes:
                tar.add(fuente / n, arcname=f"datos/perfiles/{n}")
            manifiesto_ruta = Path(carpeta) / "manifiesto.json"
            manifiesto_ruta.write_text(json.dumps(manifiesto, indent=2))
            tar.add(manifiesto_ruta, arcname="datos/manifiesto.json")
        salida.chmod(0o600)
        manifiesto["lista_usuarios"] = [(f[0], f[1], f[2], f[3]) for f in usuarios]
        return manifiesto


def principal(argv: list[str]) -> int:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("salida", type=Path)
    p.add_argument("--backend", type=Path, default=Path(__file__).resolve().parents[2] / "backend")
    p.add_argument("--excluir", default="", help="correos separados por comas")
    args = p.parse_args(argv)
    resumen = preparar(args.backend, args.salida, [c for c in args.excluir.split(",") if c.strip()])
    print(f"Paquete listo: {args.salida} ({resumen['usuarios']} cuentas, {resumen['imagenes']} imágenes, {resumen['excluidos']} cuentas excluidas).")
    for id_, nombre, correo, rol in resumen["lista_usuarios"]:
        print(f"  #{id_} {nombre} <{correo}> [{rol}]")
    return 0


if __name__ == "__main__":
    sys.exit(principal(sys.argv[1:]))
