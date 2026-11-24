#!/usr/bin/env python3
"""Copia de seguridad de TFlix: base de datos e imágenes de perfil, con rotación y ensayo de restauración.

Uso:
  copia_seguridad.py copiar [--destino DIR] [--conservar 7]
  copia_seguridad.py verificar ARCHIVO
  copia_seguridad.py restaurar ARCHIVO --en DIR_VACIO

«restaurar» nunca pisa la instalación en marcha: deja la base y las imágenes en un directorio nuevo y comprueba que son legibles.
Las copias contienen datos personales (correos, hashes de contraseñas, fotos): se crean solo para el propietario (0700/0600).
"""

from __future__ import annotations

import argparse
import hashlib
import io
import json
import re
import sqlite3
import subprocess
import sys
import tarfile
import tempfile
from datetime import datetime
from pathlib import Path

RAIZ = Path(__file__).resolve().parent.parent
BACKEND = RAIZ / "backend"
PATRON = re.compile(r"^tflix-copia-\d{8}-\d{6}\.tar\.gz$")
CONTENEDOR_DB = "tflix-db"
VERSION = 1


class ErrorCopia(Exception):
    pass


def leer_entorno(ruta: Path) -> dict[str, str]:
    datos: dict[str, str] = {}
    if ruta.is_file():
        for linea in ruta.read_text().splitlines():
            if "=" in linea and not linea.lstrip().startswith("#"):
                clave, valor = linea.split("=", 1)
                datos[clave.strip()] = valor.strip().strip("\"'")
    return datos


def sha256(datos: bytes) -> str:
    return hashlib.sha256(datos).hexdigest()


def volcar_sqlite(origen: Path) -> bytes:
    """Copia coherente de una base SQLite en uso (API de copia de SQLite, no cp)."""
    if not origen.is_file():
        raise ErrorCopia(f"No existe la base de datos: {origen}")
    with tempfile.TemporaryDirectory() as carpeta:
        destino = Path(carpeta) / "copia.sqlite"
        with sqlite3.connect(f"file:{origen}?mode=ro", uri=True) as a, sqlite3.connect(destino) as b:
            a.backup(b)
        b = sqlite3.connect(destino)
        try:
            if b.execute("PRAGMA integrity_check").fetchone()[0] != "ok":
                raise ErrorCopia("La copia de la base de datos no pasa la comprobación de integridad.")
        finally:
            b.close()
        return destino.read_bytes()


def volcar_postgres(entorno: dict[str, str], ejecutar=subprocess.run) -> bytes:
    usuario = entorno.get("DB_USERNAME", "tflix")
    base = entorno.get("DB_DATABASE", "tflix")
    r = ejecutar(["docker", "exec", CONTENEDOR_DB, "pg_dump", "-U", usuario, "-Fc", base], capture_output=True)
    if r.returncode != 0 or not r.stdout:
        raise ErrorCopia("pg_dump falló: ¿está en marcha el contenedor de PostgreSQL?")
    return r.stdout


def archivos_imagenes(carpeta: Path) -> list[Path]:
    return sorted(p for p in carpeta.rglob("*") if p.is_file() and not p.is_symlink()) if carpeta.is_dir() else []


def anadir(tar: tarfile.TarFile, nombre: str, datos: bytes, momento: float) -> None:
    info = tarfile.TarInfo(nombre)
    info.size = len(datos)
    info.mtime = int(momento)
    info.mode = 0o600
    tar.addfile(info, io.BytesIO(datos))


def crear_copia(destino: Path, conservar: int = 7, backend: Path = BACKEND, ahora: datetime | None = None, ejecutar=subprocess.run) -> Path:
    if conservar < 1:
        raise ErrorCopia("Hay que conservar al menos una copia.")
    ahora = ahora or datetime.now()
    entorno = leer_entorno(backend / ".env")
    motor = entorno.get("DB_CONNECTION", "sqlite")
    imagenes = backend / "storage" / "app" / "private" / "perfiles"
    # Primero las imágenes y luego la base: una foto sin fila se descarta sola, una fila sin foto dejaría un perfil roto.
    ficheros = {f"imagenes/{p.relative_to(imagenes).as_posix()}": p.read_bytes() for p in archivos_imagenes(imagenes)}
    if motor == "sqlite":
        ruta = Path(entorno.get("DB_DATABASE") or backend / "database" / "database.sqlite")
        ficheros["base/database.sqlite"] = volcar_sqlite(ruta if ruta.is_absolute() else backend / ruta)
    elif motor == "pgsql":
        ficheros["base/tflix.dump"] = volcar_postgres(entorno, ejecutar)
    else:
        raise ErrorCopia(f"Motor de base de datos no admitido: {motor}")
    manifiesto = {"version": VERSION, "fecha": ahora.isoformat(timespec="seconds"), "motor": motor, "ficheros": {n: {"sha256": sha256(d), "bytes": len(d)} for n, d in ficheros.items()}}
    destino.mkdir(parents=True, exist_ok=True)
    destino.chmod(0o700)
    final = destino / f"tflix-copia-{ahora:%Y%m%d-%H%M%S}.tar.gz"
    parcial = final.with_suffix(".tmp")
    with tarfile.open(parcial, "w:gz") as tar:
        anadir(tar, "manifiesto.json", json.dumps(manifiesto, indent=2).encode(), ahora.timestamp())
        for nombre, datos in ficheros.items():
            anadir(tar, nombre, datos, ahora.timestamp())
    parcial.chmod(0o600)
    parcial.replace(final)   # la copia aparece completa o no aparece
    rotar(destino, conservar)
    return final


def rotar(destino: Path, conservar: int) -> list[Path]:
    """Deja las últimas «conservar» copias; solo toca ficheros con el nombre de una copia de TFlix."""
    copias = sorted(p for p in destino.iterdir() if p.is_file() and not p.is_symlink() and PATRON.match(p.name))
    borradas = copias[:-conservar] if len(copias) > conservar else []
    for p in borradas:
        p.unlink()
    return borradas


def leer_copia(archivo: Path) -> tuple[dict, dict[str, bytes]]:
    """Lee y comprueba una copia: nombres seguros, tamaños razonables y huellas del manifiesto."""
    if not archivo.is_file():
        raise ErrorCopia(f"No existe la copia: {archivo}")
    contenido: dict[str, bytes] = {}
    try:
        with tarfile.open(archivo, "r:gz") as tar:
            for miembro in tar.getmembers():
                nombre = miembro.name
                if not miembro.isfile() or nombre.startswith("/") or ".." in Path(nombre).parts:
                    raise ErrorCopia(f"Entrada no permitida en la copia: {nombre}")
                if not (nombre == "manifiesto.json" or nombre.startswith(("base/", "imagenes/"))):
                    raise ErrorCopia(f"Entrada inesperada en la copia: {nombre}")
                contenido[nombre] = tar.extractfile(miembro).read()
    except (tarfile.TarError, EOFError, OSError) as error:
        raise ErrorCopia(f"La copia está dañada: {error}") from error
    if "manifiesto.json" not in contenido:
        raise ErrorCopia("La copia no tiene manifiesto.")
    try:
        manifiesto = json.loads(contenido.pop("manifiesto.json"))
        esperados = manifiesto["ficheros"]
    except (ValueError, KeyError, TypeError) as error:
        raise ErrorCopia("El manifiesto de la copia no es válido.") from error
    if set(esperados) != set(contenido):
        raise ErrorCopia("Los ficheros de la copia no coinciden con su manifiesto.")
    for nombre, datos in contenido.items():
        if sha256(datos) != esperados[nombre]["sha256"] or len(datos) != esperados[nombre]["bytes"]:
            raise ErrorCopia(f"El fichero {nombre} está alterado o incompleto.")
    return manifiesto, contenido


def restaurar_ensayo(archivo: Path, destino: Path, ejecutar=subprocess.run) -> dict:
    """Restaura en un directorio NUEVO (nunca sobre la instalación) y comprueba que la base se lee."""
    manifiesto, contenido = leer_copia(archivo)
    if destino.exists() and any(destino.iterdir()):
        raise ErrorCopia("El directorio de restauración debe estar vacío o no existir.")
    destino.mkdir(parents=True, exist_ok=True)
    destino.chmod(0o700)
    for nombre, datos in contenido.items():
        ruta = destino / nombre
        ruta.parent.mkdir(parents=True, exist_ok=True)
        ruta.write_bytes(datos)
        ruta.chmod(0o600)
    resultado = {"motor": manifiesto["motor"], "imagenes": sum(1 for n in contenido if n.startswith("imagenes/"))}
    if manifiesto["motor"] == "sqlite":
        base = sqlite3.connect(destino / "base" / "database.sqlite")
        try:
            if base.execute("PRAGMA integrity_check").fetchone()[0] != "ok":
                raise ErrorCopia("La base restaurada no pasa la comprobación de integridad.")
            resultado["tablas"] = base.execute("SELECT count(*) FROM sqlite_master WHERE type='table'").fetchone()[0]
        finally:
            base.close()
    else:
        resultado["tablas"] = probar_pg_restore(destino / "base" / "tflix.dump", ejecutar)
    return resultado


def probar_pg_restore(volcado: Path, ejecutar=subprocess.run) -> int:
    """Restaura el volcado en una base temporal del contenedor, cuenta sus tablas y la borra."""
    nombre = "tflix_ensayo_restauracion"
    pasos = [
        ["docker", "exec", CONTENEDOR_DB, "dropdb", "-U", "tflix", "--if-exists", nombre],
        ["docker", "exec", CONTENEDOR_DB, "createdb", "-U", "tflix", nombre],
    ]
    for paso in pasos:
        if ejecutar(paso, capture_output=True).returncode != 0:
            raise ErrorCopia("No se pudo preparar la base temporal del ensayo.")
    try:
        r = ejecutar(["docker", "exec", "-i", CONTENEDOR_DB, "pg_restore", "-U", "tflix", "-d", nombre, "--no-owner"], input=volcado.read_bytes(), capture_output=True)
        if r.returncode != 0:
            raise ErrorCopia("pg_restore falló al restaurar el volcado.")
        c = ejecutar(["docker", "exec", CONTENEDOR_DB, "psql", "-U", "tflix", "-d", nombre, "-Atc", "select count(*) from information_schema.tables where table_schema='public'"], capture_output=True, text=True)
        return int(c.stdout.strip() or 0)
    finally:
        ejecutar(["docker", "exec", CONTENEDOR_DB, "dropdb", "-U", "tflix", "--if-exists", nombre], capture_output=True)


def principal(argv: list[str] | None = None) -> int:
    analizador = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = analizador.add_subparsers(dest="orden", required=True)
    c = sub.add_parser("copiar")
    c.add_argument("--destino", type=Path, default=RAIZ / "copias")
    c.add_argument("--conservar", type=int, default=7)
    v = sub.add_parser("verificar")
    v.add_argument("archivo", type=Path)
    r = sub.add_parser("restaurar")
    r.add_argument("archivo", type=Path)
    r.add_argument("--en", type=Path, required=True)
    args = analizador.parse_args(argv)
    try:
        if args.orden == "copiar":
            print(f"Copia creada: {crear_copia(args.destino, args.conservar)}")
        elif args.orden == "verificar":
            manifiesto, contenido = leer_copia(args.archivo)
            print(f"Copia correcta ({manifiesto['motor']}, {manifiesto['fecha']}, {len(contenido)} ficheros).")
        else:
            print(f"Restauración de ensayo correcta en {args.en}: {restaurar_ensayo(args.archivo, args.en)}")
    except ErrorCopia as error:
        print(f"Error: {error}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(principal())
