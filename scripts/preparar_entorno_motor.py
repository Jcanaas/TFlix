#!/usr/bin/env python3
"""Prepara el secreto compartido local sin mostrarlo ni reemplazar credenciales."""

from pathlib import Path
import os
import re
import secrets
from urllib.parse import urlsplit

TRACKERS_POR_DEFECTO = (
    "udp://tracker.opentrackr.org:1337/announce,udp://tracker.demonii.com:1337/announce,"
    "udp://tracker.openbittorrent.com:6969/announce,udp://tracker.torrent.eu.org:451/announce,"
    "udp://exodus.desync.com:6969/announce,udp://open.stealth.si:80/announce,"
    "udp://tracker.dler.org:6969/announce"
)


def preparar(raiz):
    laravel = raiz / "backend/.env"
    motor = raiz / "backend/streaming/.env.motor"
    archivos = [laravel, motor]
    textos = [
        laravel.read_text(),
        motor.read_text()
        if motor.exists()
        else (motor.parent / "env.motor.ejemplo").read_text(),
    ]
    valores = []
    for texto in textos:
        coincidencias = re.findall(r"^TFLIX_STREAM_SECRET=(.*)$", texto, re.M)
        if len(coincidencias) > 1:
            raise ValueError("Hay definiciones duplicadas de TFLIX_STREAM_SECRET.")
        valor = coincidencias[0].strip().strip("\"'") if coincidencias else ""
        if valor and not re.fullmatch(r"[a-f0-9]{64,128}", valor):
            raise ValueError(
                "El secreto existente no es válido; revísalo antes de continuar."
            )
        valores.append(valor)

    coincidencias_trackers = re.findall(
        r"^TFLIX_STREAM_TRACKER_URLS=(.*)$", textos[0], re.M
    )
    if len(coincidencias_trackers) > 1:
        raise ValueError("Hay definiciones duplicadas de TFLIX_STREAM_TRACKER_URLS.")
    urls = (
        coincidencias_trackers[0].strip().strip("\"'")
        if coincidencias_trackers
        else TRACKERS_POR_DEFECTO
    )
    if not coincidencias_trackers:
        textos[0] = (
            textos[0].rstrip("\n") + "\nTFLIX_STREAM_TRACKER_URLS=" + urls + "\n"
        )
    hosts = []
    if urls:
        for url in urls.split(","):
            url = url.strip()
            try:
                partes = urlsplit(url)
                puerto = partes.port
            except ValueError as error:
                raise ValueError(
                    "TFLIX_STREAM_TRACKER_URLS contiene una URL no válida."
                ) from error
            host = partes.hostname or ""
            if (
                partes.scheme not in {"udp", "http", "https", "ws", "wss"}
                or not re.fullmatch(
                    r"(?=.{1,253}$)[a-z0-9-]+(?:\.[a-z0-9-]+)+", host, re.I
                )
                or partes.username is not None
                or partes.password is not None
                or partes.query
                or partes.fragment
                or (puerto is not None and not 1 <= puerto <= 65535)
                or len(url) > 2048
            ):
                raise ValueError(
                    "Cada tracker debe ser una URL announce DNS sin credenciales, consulta ni fragmento."
                )
            if host.lower() not in hosts:
                hosts.append(host.lower())
        if len(hosts) > 20:
            raise ValueError("Se admiten como máximo 20 trackers.")

    texto_motor = textos[1]
    if urls:
        linea_trackers = "TFLIX_STREAM_TRACKERS=" + ",".join(hosts)
        texto_motor = re.sub(
            r"^TFLIX_STREAM_TRACKERS=.*$", linea_trackers, texto_motor, flags=re.M
        )
        if not re.search(r"^TFLIX_STREAM_TRACKERS=", textos[1], re.M):
            texto_motor = texto_motor.rstrip("\n") + "\n" + linea_trackers + "\n"
    existentes = set(filter(None, valores))
    if len(existentes) > 1:
        raise ValueError(
            "Los secretos existentes no coinciden; no se ha modificado nada."
        )
    secreto = next(iter(existentes)) if existentes else secrets.token_hex(32)
    textos[1] = texto_motor
    for archivo, texto in zip(archivos, textos):
        linea = "TFLIX_STREAM_SECRET=" + secreto
        nuevo = re.sub(r"^TFLIX_STREAM_SECRET=.*$", linea, texto, flags=re.M)
        if not re.search(r"^TFLIX_STREAM_SECRET=", texto, re.M):
            nuevo = texto.rstrip("\n") + "\n" + linea + "\n"
        # Crear con permisos privados desde el primer byte; conservar el resto del entorno.
        descriptor = os.open(archivo, os.O_WRONLY | os.O_CREAT, 0o600)
        with os.fdopen(descriptor, "w") as salida:
            os.fchmod(salida.fileno(), 0o600)
            salida.write(nuevo)
            salida.truncate()


if __name__ == "__main__":
    preparar(Path(__file__).resolve().parent.parent)
    print("Entorno del motor preparado; secreto compartido configurado sin mostrarlo.")
