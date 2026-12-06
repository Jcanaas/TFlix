"""Regresión del entorno heredado al arrancar los servicios locales."""

from pathlib import Path
import os
import subprocess
import tempfile
import unittest


class PruebasArranqueLocal(unittest.TestCase):
    def test_parar_proceso_admite_pid_inexistente(self):
        for nombre in ("arrancar_tflix.sh",):
            with self.subTest(lanzador=nombre), tempfile.TemporaryDirectory() as directorio:
                guion = (Path(__file__).parent / nombre).read_text()
                inicio = guion.index("pid_en_marcha() {")
                fin = guion.index("estado() {")
                resultado = subprocess.run(
                    [
                        "sh",
                        "-eu",
                        "-c",
                        guion[inicio:fin] + '\nparar_proceso "$1"',
                        "sh",
                        str(Path(directorio) / "inexistente.pid"),
                    ],
                    capture_output=True,
                    text=True,
                )
                self.assertEqual(resultado.returncode, 0, resultado.stderr)

    def test_el_lanzador_de_mac_delega_en_el_principal(self):
        mac = Path(__file__).parent / "arrancar_tflix_mac.sh"
        self.assertIn('exec "$(dirname "$0")/arrancar_tflix.sh" "$@"', mac.read_text())
        self.assertEqual(subprocess.run(["sh", "-n", str(mac)], capture_output=True).returncode, 0)

    def test_migraciones_no_dependen_de_postgresql(self):
        guion = (Path(__file__).parent / "arrancar_tflix.sh").read_text()
        bloque = guion.split('  mkdir -p "$run_dir"', 1)[1].split(
            '  "$raiz/scripts/arrancar_motor.sh" arrancar', 1
        )[0]
        with tempfile.TemporaryDirectory() as directorio:
            resultado = subprocess.run(
                [
                    "sh",
                    "-eu",
                    "-c",
                    "db_configurada() { return 1; }; "
                    "python3() { return 0; }; "
                    'php() { case "$*" in "artisan config:clear"|"artisan migrate --force") return 0;; *) return 1;; esac; }; '
                    + bloque,
                ],
                env=dict(
                    os.environ, raiz=directorio, backend=directorio, run_dir=directorio
                ),
                capture_output=True,
                text=True,
            )
            self.assertEqual(resultado.returncode, 0, resultado.stderr)
            self.assertTrue((Path(directorio) / "migraciones.log").exists())

    def test_vite_no_hereda_ci_y_conserva_protecciones(self):
        guion = (Path(__file__).parent / "arrancar_tflix.sh").read_text()
        # Ejecutar el mismo bloque de Vite, sustituyendo únicamente npm por un
        # observador: no necesita Docker ni abre puertos durante los tests.
        bloque = guion.split("    exec npm run dev", 1)[0].rsplit("  (", 1)[1]
        with tempfile.TemporaryDirectory() as directorio:
            entorno = dict(os.environ, CI="true", LARAVEL_FORGE="protegido")
            for ci in ("true", "false", ""):
                with self.subTest(CI=ci):
                    entorno["CI"] = ci
                    resultado = subprocess.run(
                        [
                            "sh",
                            "-eu",
                            "-c",
                            bloque + '\n test "${CI+x}" != x; '
                            'test "$LARAVEL_FORGE" = protegido',
                            "sh",
                        ],
                        env=dict(entorno, backend=directorio),
                        capture_output=True,
                        text=True,
                    )
                    self.assertEqual(resultado.returncode, 0, resultado.stderr)


class PruebasRedLocal(unittest.TestCase):
    """La app se abre a la red local por defecto y se puede cerrar con TFLIX_HOST=127.0.0.1."""

    guion = (Path(__file__).parent / "arrancar_tflix.sh").read_text()

    def ejecutar(self, host, extra=""):
        # Se cargan solo las funciones de red (sin ejecutar el script): host, en_red_local, ip_local y direcciones.
        inicio = self.guion.index("host=${TFLIX_HOST")
        fin = self.guion.index("pid_en_marcha() {")
        bloque = self.guion[inicio:fin].replace(
            "ip -4 route get 1.1.1.1 2>/dev/null | sed -n 's/.* src \\([0-9.]*\\).*/\\1/p' | head -n 1", "echo 192.168.1.50"
        )
        entorno = {k: v for k, v in os.environ.items() if k != "TFLIX_HOST"}
        if host is not None:
            entorno["TFLIX_HOST"] = host
        return subprocess.run(
            ["sh", "-eu", "-c", "puerto_laravel=8000\n" + bloque + extra],
            env=entorno, capture_output=True, text=True,
        )

    def test_por_defecto_se_abre_a_la_red_y_enseña_la_direccion_de_la_red(self):
        r = self.ejecutar(None, "\nen_red_local && direcciones")
        self.assertEqual(r.returncode, 0, r.stderr)
        self.assertEqual(r.stdout.split("\n")[:2], ["http://127.0.0.1:8000", "http://192.168.1.50:8000 (red local)"])

    def test_con_host_local_no_se_abre_ni_se_enseña_la_ip(self):
        for host in ("127.0.0.1", "localhost"):
            with self.subTest(host=host):
                r = self.ejecutar(host, "\nif en_red_local; then echo abierta; else echo cerrada; fi; direcciones")
                self.assertEqual(r.stdout.split("\n")[:2], ["cerrada", "http://127.0.0.1:8000"])

    def test_el_servidor_se_arranca_con_el_host_y_sin_depuracion_en_red(self):
        self.assertIn('php artisan serve --no-reload --host="$host"', self.guion)
        self.assertIn("APP_DEBUG=false BOOST_BROWSER_LOGS_WATCHER=false", self.guion)
        self.assertIn('rm -f "$backend/public/hot"', self.guion)
        self.assertNotIn("--host=0.0.0.0", self.guion)   # el host sale siempre de TFLIX_HOST


if __name__ == "__main__":
    unittest.main()
