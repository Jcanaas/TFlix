#!/usr/bin/env python3
"""Proxy de un único origen HTTP local para reproducción progresiva."""

import argparse
import http.client
import ipaddress
import re
import socket
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from typing import cast
from urllib.parse import urlsplit

TAMANO_BLOQUE = 64 * 1024
CABECERAS = ("Content-Range", "Content-Length", "Accept-Ranges", "Content-Type")
RANGO = re.compile(r"bytes=(?:[0-9]+-[0-9]*|-[0-9]+)\Z", re.ASCII)


def validar_origen(url):
    """Acepta solo IP literal IPv4 de loopback, sin credenciales ni fragmento."""
    try:
        partes = urlsplit(url)
        ip = ipaddress.ip_address(partes.hostname or "")
        puerto = partes.port if partes.port is not None else 80
        if (
            partes.scheme != "http"
            or ip.version != 4
            or not ip.is_loopback
            or partes.username is not None
            or partes.password is not None
            or partes.fragment
            or not 1 <= puerto <= 65535
        ):
            raise ValueError
        ruta = partes.path or "/"
        if partes.query:
            ruta += "?" + partes.query
        # HTTPConnection exige un destino ASCII sin caracteres de control.
        ruta.encode("ascii")
        if any(ord(c) <= 32 or ord(c) == 127 for c in ruta):
            raise ValueError
        return str(ip), puerto, ruta
    except (ValueError, UnicodeError):
        raise ValueError(
            "El origen debe ser una URL HTTP con IP IPv4 literal de loopback"
        ) from None


class ServidorProxy(ThreadingHTTPServer):
    daemon_threads = True

    def __init__(self, direccion, origen, espera=10.0):
        self.origen = validar_origen(origen)
        if not 0 < espera < float("inf"):
            raise ValueError("El tiempo de espera debe ser positivo y finito")
        self.espera = espera
        super().__init__(direccion, ManejadorProxy)

    def handle_error(self, request, client_address):
        # socketserver imprimiría excepciones y datos del cliente en stderr.
        pass


class ManejadorProxy(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def setup(self):
        super().setup()
        self.connection.settimeout(cast(ServidorProxy, self.server).espera)

    def log_message(self, format, *argumentos):
        # Las peticiones y los errores pueden contener datos sensibles.
        pass

    def error_vacio(self, estado):
        self.send_response(estado)
        self.send_header("Content-Length", "0")
        self.send_header("Connection", "close")
        self.end_headers()
        self.close_connection = True

    def do_HEAD(self):
        self.transmitir()

    def do_GET(self):
        self.transmitir()

    def transmitir(self):
        if self.path != "/stream":
            self.error_vacio(404)
            return
        rangos = self.headers.get_all("Range", [])
        if len(rangos) > 1 or (rangos and not RANGO.fullmatch(rangos[0])):
            self.error_vacio(400)
            return

        servidor = cast(ServidorProxy, self.server)
        host, puerto, ruta = servidor.origen
        conexion = http.client.HTTPConnection(host, puerto, timeout=servidor.espera)
        enviadas = False
        try:
            cabeceras = {"Accept-Encoding": "identity"}
            if rangos:
                cabeceras["Range"] = rangos[0]
            conexion.request(self.command, ruta, headers=cabeceras)
            respuesta = conexion.getresponse()
            if respuesta.status not in (200, 206, 416):
                self.error_vacio(502)
                return
            self.send_response(respuesta.status)
            for nombre in CABECERAS:
                for valor in respuesta.headers.get_all(nombre, []):
                    self.send_header(nombre, valor)
            # El origen puede usar chunked o cerrar sin longitud: no reenviamos
            # Transfer-Encoding, por lo que delimitamos siempre con el cierre.
            self.send_header("Connection", "close")
            self.close_connection = True
            enviadas = True
            self.end_headers()
            if self.command == "GET":
                while bloque := respuesta.read1(TAMANO_BLOQUE):
                    self.wfile.write(bloque)
        except (OSError, http.client.HTTPException, ValueError) as error:
            self.close_connection = True
            if not enviadas:
                try:
                    self.error_vacio(
                        504
                        if isinstance(error, (TimeoutError, socket.timeout))
                        else 502
                    )
                except OSError:
                    pass
        finally:
            conexion.close()


def main():
    analizador = argparse.ArgumentParser(
        description="Sirve un origen HTTP local en /stream."
    )
    analizador.add_argument(
        "--origen", required=True, help="URL HTTP fija con IP IPv4 literal de loopback"
    )
    analizador.add_argument(
        "--host",
        default="127.0.0.1",
        help="Dirección de escucha (por defecto 127.0.0.1)",
    )
    analizador.add_argument(
        "--puerto", type=int, default=8765, help="Puerto de escucha (por defecto 8765)"
    )
    analizador.add_argument(
        "--espera",
        type=float,
        default=10,
        help="Tiempo máximo de inactividad de socket en segundos",
    )
    args = analizador.parse_args()
    try:
        servidor = ServidorProxy((args.host, args.puerto), args.origen, args.espera)
    except (ValueError, OSError, OverflowError):
        analizador.error("Configuración inválida o dirección de escucha no disponible")
    try:
        servidor.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        servidor.server_close()


if __name__ == "__main__":
    main()
