"""Pruebas de preparación del entorno sin credenciales reales."""

from pathlib import Path
import subprocess
import tempfile
import unittest

from scripts.preparar_entorno_motor import preparar


class ValidarTrackersTest(unittest.TestCase):
    def test_validacion_portable_acepta_dns_y_rechaza_valores_invalidos(self):
        guion = (Path(__file__).parent / "arrancar_motor.sh").read_text()
        inicio = guion.index('    if [ -n "$trackers" ]; then')
        fin = guion.index("\n    dns=", inicio)
        bloque = guion[inicio:fin]

        for trackers, codigo_esperado in (
            ("tracker.example,secure.example", 0),
            ("tracker.example,bad:tracker", 1),
            ("a" * 250 + ".example", 1),
        ):
            with self.subTest(trackers=trackers):
                resultado = subprocess.run(
                    ["sh", "-eu", "-c", f'trackers=$1\n{bloque}', "sh", trackers],
                    capture_output=True,
                    text=True,
                )
                self.assertEqual(resultado.returncode, codigo_esperado, resultado.stderr)


class PrepararEntornoTest(unittest.TestCase):
    def test_crea_secreto_compartido_privado_y_es_idempotente(self):
        with tempfile.TemporaryDirectory() as temporal:
            raiz = Path(temporal)
            motor = raiz / "backend/streaming"
            motor.mkdir(parents=True)
            laravel = raiz / "backend/.env"
            laravel.write_text("OTRA=valor\nTFLIX_STREAM_SECRET=\n")
            (motor / "env.motor.ejemplo").write_text("TFLIX_STREAM_SECRET=\n")
            preparar(raiz)
            anterior = laravel.read_text()
            self.assertIn("OTRA=valor\n", anterior)
            self.assertIn((motor / ".env.motor").read_text().splitlines()[0], anterior)
            self.assertIn(
                "TFLIX_STREAM_TRACKERS=tracker.opentrackr.org,tracker.demonii.com",
                (motor / ".env.motor").read_text(),
            )
            self.assertEqual(laravel.stat().st_mode & 0o777, 0o600)
            self.assertEqual((motor / ".env.motor").stat().st_mode & 0o777, 0o600)
            preparar(raiz)
            self.assertEqual(anterior, laravel.read_text())

    def test_conserva_secreto_existente_y_rechaza_conflictos(self):
        with tempfile.TemporaryDirectory() as temporal:
            raiz = Path(temporal)
            motor = raiz / "backend/streaming"
            motor.mkdir(parents=True)
            laravel = raiz / "backend/.env"
            texto = "TFLIX_STREAM_SECRET=" + "a" * 64 + "\n"
            laravel.write_text(texto)
            (motor / "env.motor.ejemplo").write_text("TFLIX_STREAM_SECRET=\n")
            preparar(raiz)
            anterior = laravel.read_text()
            self.assertIn(texto, (motor / ".env.motor").read_text())
            (motor / ".env.motor").write_text("TFLIX_STREAM_SECRET=" + "b" * 64)
            with self.assertRaises(ValueError):
                preparar(raiz)
            self.assertEqual(laravel.read_text(), anterior)

    def test_sincroniza_solo_hosts_de_trackers_con_urls_privadas(self):
        with tempfile.TemporaryDirectory() as temporal:
            raiz = Path(temporal)
            motor = raiz / "backend/streaming"
            motor.mkdir(parents=True)
            laravel = raiz / "backend/.env"
            laravel.write_text(
                "TFLIX_STREAM_SECRET=\n"
                "TFLIX_STREAM_TRACKER_URLS=udp://tracker.example:80/announce,https://secure.example/announce\n"
            )
            (motor / "env.motor.ejemplo").write_text(
                "TFLIX_STREAM_SECRET=\nTFLIX_STREAM_TRACKERS=\n"
            )
            preparar(raiz)
            contenido_motor = (motor / ".env.motor").read_text()
            self.assertIn(
                "TFLIX_STREAM_TRACKERS=tracker.example,secure.example", contenido_motor
            )
            self.assertIn(
                "TFLIX_STREAM_TRACKER_URLS=udp://tracker.example:80/announce,https://secure.example/announce",
                laravel.read_text(),
            )
