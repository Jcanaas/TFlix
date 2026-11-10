"""Pruebas HTTP de extremo a extremo del proxy local."""

import contextlib
import http.client
import socket
import threading
import time
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

from stream_proxy import ServidorProxy, validar_origen

DATOS = bytes(range(256)) * 1024


class ServidorOrigen(ThreadingHTTPServer):
    def handle_error(self, request, client_address):
        pass


class Origen(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"
    solicitudes = []

    def log_message(self, format, *args):
        pass

    def do_HEAD(self):
        self.responder()

    def do_GET(self):
        self.responder()

    def responder(self):
        type(self).solicitudes.append(
            (self.command, self.path, self.headers.get("Range"))
        )
        if self.path.startswith("/redireccion"):
            self.send_response(302)
            self.send_header("Location", "http://127.0.0.1:1/secreto")
            self.send_header("Content-Length", "0")
            self.end_headers()
            return
        if self.path == "/espera":
            time.sleep(0.3)
            return
        if self.path == "/corte":
            self.send_response(200)
            self.send_header("Content-Length", "100")
            self.end_headers()
            self.wfile.write(b"abc")
            self.close_connection = True
            return
        contenido = DATOS
        estado = 200
        rango = self.headers.get("Range")
        cabecera_rango = None
        if rango:
            inicio, fin = rango[6:].split("-")
            if not inicio:
                inicio = max(0, len(DATOS) - int(fin))
                fin = len(DATOS) - 1
            else:
                inicio = int(inicio)
                fin = min(int(fin) if fin else len(DATOS) - 1, len(DATOS) - 1)
            if inicio >= len(DATOS) or inicio > fin:
                estado, contenido = 416, b""
                cabecera_rango = f"bytes */{len(DATOS)}"
            else:
                estado = 206
                contenido = DATOS[inicio : fin + 1]
                cabecera_rango = f"bytes {inicio}-{fin}/{len(DATOS)}"
        self.send_response(estado)
        self.send_header("Content-Length", str(len(contenido)))
        self.send_header("Content-Type", "video/mp4")
        self.send_header("Accept-Ranges", "bytes")
        if cabecera_rango:
            self.send_header("Content-Range", cabecera_rango)
        self.end_headers()
        if self.command == "GET":
            try:
                self.wfile.write(contenido)
            except OSError:
                pass


@contextlib.contextmanager
def activo(servidor):
    hilo = threading.Thread(
        target=servidor.serve_forever, kwargs={"poll_interval": 0.01}, daemon=True
    )
    hilo.start()
    try:
        yield servidor
    finally:
        servidor.shutdown()
        servidor.server_close()
        hilo.join()


class PruebasProxy(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.origen = ServidorOrigen(("127.0.0.1", 0), Origen)
        cls.contexto = activo(cls.origen)
        cls.contexto.__enter__()
        cls.puerto = cls.origen.server_port

    @classmethod
    def tearDownClass(cls):
        cls.contexto.__exit__(None, None, None)

    @contextlib.contextmanager
    def proxy(self, ruta="/video?clave=secreta", espera=1.0, puerto=None):
        url = f"http://127.0.0.1:{puerto or self.puerto}{ruta}"
        with activo(ServidorProxy(("127.0.0.1", 0), url, espera)) as servidor:
            yield servidor.server_port

    def solicitar(self, puerto, metodo="GET", ruta="/stream", headers=None):
        conexion = http.client.HTTPConnection("127.0.0.1", puerto, timeout=2)
        try:
            conexion.request(metodo, ruta, headers=headers or {})
            respuesta = conexion.getresponse()
            return respuesta.status, dict(respuesta.getheaders()), respuesta.read()
        finally:
            conexion.close()

    def test_get_head_y_cabeceras(self):
        with self.proxy() as puerto:
            for metodo in ("GET", "HEAD"):
                estado, cabeceras, cuerpo = self.solicitar(puerto, metodo)
                self.assertEqual(estado, 200)
                self.assertEqual(cuerpo, DATOS if metodo == "GET" else b"")
                self.assertEqual(cabeceras["Content-Length"], str(len(DATOS)))
                self.assertEqual(cabeceras["Content-Type"], "video/mp4")
                self.assertEqual(cabeceras["Accept-Ranges"], "bytes")
                self.assertEqual(
                    Origen.solicitudes[-1], (metodo, "/video?clave=secreta", None)
                )

    def test_rangos_y_reconexion(self):
        with self.proxy() as puerto:
            for rango, esperado, contenido in [
                ("bytes=0-0", f"bytes 0-0/{len(DATOS)}", DATOS[:1]),
                ("bytes=10-19", f"bytes 10-19/{len(DATOS)}", DATOS[10:20]),
                ("bytes=262140-", f"bytes 262140-262143/{len(DATOS)}", DATOS[262140:]),
                ("bytes=-3", f"bytes 262141-262143/{len(DATOS)}", DATOS[-3:]),
                (
                    "bytes=262143-999999",
                    f"bytes 262143-262143/{len(DATOS)}",
                    DATOS[-1:],
                ),
            ]:
                with self.subTest(rango=rango):
                    estado, cabeceras, cuerpo = self.solicitar(
                        puerto, headers={"Range": rango}
                    )
                    self.assertEqual((estado, cuerpo), (206, contenido))
                    self.assertEqual(cabeceras["Content-Range"], esperado)
                    self.assertEqual(int(cabeceras["Content-Length"]), len(contenido))
            estado, cabeceras, cuerpo = self.solicitar(
                puerto, headers={"Range": "bytes=262144-"}
            )
            self.assertEqual(
                (estado, cuerpo, cabeceras["Content-Range"]),
                (416, b"", f"bytes */{len(DATOS)}"),
            )
            estado, cabeceras, cuerpo = self.solicitar(
                puerto, "HEAD", headers={"Range": "bytes=0-2"}
            )
            self.assertEqual(
                (estado, cuerpo, cabeceras["Content-Length"]), (206, b"", "3")
            )

    def test_rangos_invalidos_y_destinos_cliente(self):
        with self.proxy() as puerto:
            for rango in (
                "bytes=0-1,3-4",
                "bytes=",
                "items=0-1",
                "bytes= -1",
                "bytes=a-b",
            ):
                self.assertEqual(
                    self.solicitar(puerto, headers={"Range": rango})[0], 400
                )
            for ruta in (
                "/otro",
                "/stream?url=http://127.0.0.1/",
                "http://127.0.0.1/stream",
            ):
                self.assertEqual(self.solicitar(puerto, ruta=ruta)[0], 404)
            conexion = http.client.HTTPConnection("127.0.0.1", puerto)
            conexion.putrequest("GET", "/stream")
            conexion.putheader("Range", "bytes=0-1")
            conexion.putheader("Range", "bytes=2-3")
            conexion.endheaders()
            self.assertEqual(conexion.getresponse().status, 400)
            conexion.close()

    def test_seguridad_origen(self):
        for url in (
            "http://localhost/video",
            "http://192.168.1.1/",
            "http://127.0.0.1.ejemplo/",
            "http://usuario:clave@127.0.0.1/",
            "https://127.0.0.1/",
            "http://[::1]/",
            "http://127.0.0.1/#fragmento",
            "http://127.0.0.1:99999/",
            "http://127.0.0.1/a b",
        ):
            with self.subTest(url=url), self.assertRaises(ValueError):
                validar_origen(url)
        self.assertEqual(
            validar_origen("http://127.0.0.2/a?x=1"), ("127.0.0.2", 80, "/a?x=1")
        )

    def test_fallos_y_redireccion(self):
        with self.proxy("/redireccion") as puerto:
            self.assertEqual(self.solicitar(puerto)[0], 502)
        with self.proxy("/espera", espera=0.05) as puerto:
            self.assertEqual(self.solicitar(puerto)[0], 504)
        with socket.socket() as s:
            s.bind(("127.0.0.1", 0))
            puerto_cerrado = s.getsockname()[1]
            with self.proxy(puerto=puerto_cerrado) as puerto:
                self.assertEqual(self.solicitar(puerto)[0], 502)
        with self.proxy("/corte") as puerto:
            with self.assertRaises(http.client.IncompleteRead) as error:
                self.solicitar(puerto)
            self.assertEqual(error.exception.partial, b"abc")

    def test_desconexion_cliente_no_impide_otras_peticiones(self):
        with self.proxy() as puerto:
            conexion = socket.create_connection(("127.0.0.1", puerto))
            conexion.sendall(b"GET /stream HTTP/1.1\r\nHost: localhost\r\n\r\n")
            conexion.close()
            self.assertEqual(
                self.solicitar(puerto, headers={"Range": "bytes=2-4"})[2], DATOS[2:5]
            )


if __name__ == "__main__":
    unittest.main()
