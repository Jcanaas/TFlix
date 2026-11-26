"""Pruebas del kit de despliegue: ayudante del .env, plantillas y scripts (sin tocar ningún servidor)."""

from pathlib import Path
import json
import subprocess
import sys
import tempfile
import unittest

RAIZ = Path(__file__).resolve().parent.parent
DESPLEGAR = RAIZ / "scripts" / "desplegar"
sys.path.insert(0, str(DESPLEGAR))
import poner_env  # noqa: E402


def php_lee(contenido: str) -> dict:
    """Lee el .env con el mismo analizador que usa Laravel (phpdotenv)."""
    codigo = "require 'vendor/autoload.php'; echo json_encode(Dotenv\\Dotenv::parse(file_get_contents('php://stdin')));"
    r = subprocess.run(["php", "-r", codigo], cwd=RAIZ / "backend", input=contenido, capture_output=True, text=True)
    if r.returncode != 0:
        raise AssertionError(r.stderr)
    return json.loads(r.stdout)


class PruebasEnv(unittest.TestCase):
    RAROS = ["simple", "con espacios", "con#almohadilla", "dólar$VAR y ${OTRA}", "comilla'simple", 'comilla"doble', "barra\\invertida", "m#iXX9?20&aW|G?", "", "a=b"]

    def test_los_valores_raros_llegan_intactos_a_laravel(self):
        texto = "APP_NAME=TFlix\n"
        for n, valor in enumerate(self.RAROS):
            texto = poner_env.poner(texto, f"CLAVE_{n}", valor)
        leidas = php_lee(texto)
        self.assertEqual(leidas["APP_NAME"], "TFlix")
        for n, valor in enumerate(self.RAROS):
            self.assertEqual(leidas[f"CLAVE_{n}"], valor, repr(valor))

    def test_reemplaza_sin_duplicar_y_respeta_el_resto(self):
        texto = "A=1\nB=viejo\nC=3\n"
        nuevo = poner_env.poner(poner_env.poner(texto, "B", "nuevo"), "B", "otro")
        self.assertEqual(nuevo, "A=1\nB=otro\nC=3\n")
        self.assertEqual(poner_env.poner("A=1", "Z", "9"), "A=1\nZ=9\n")
        self.assertEqual(poner_env.poner("", "Z", "9"), "Z=9\n")

    def test_solo_si_vacia_no_pisa_un_valor_existente(self):
        self.assertEqual(poner_env.poner("K=real\n", "K", "otro", True), "K=real\n")
        self.assertEqual(poner_env.poner("K=\n", "K", "nuevo", True), "K=nuevo\n")
        self.assertEqual(poner_env.poner("K=''\n", "K", "nuevo", True), "K=nuevo\n")
        self.assertEqual(poner_env.poner("A=1\n", "K", "nuevo", True), "A=1\nK=nuevo\n")

    def test_rechaza_claves_raras(self):
        for clave in ["minuscula", "CON ESPACIO", "A;rm -rf", "1ABC", ""]:
            with self.assertRaises(ValueError):
                poner_env.poner("", clave, "x")

    def test_por_linea_de_comandos_con_el_valor_en_el_entorno(self):
        with tempfile.TemporaryDirectory() as d:
            archivo = Path(d) / ".env"
            archivo.write_text("A=1\n")
            r = subprocess.run([sys.executable, str(DESPLEGAR / "poner_env.py"), str(archivo), "SECRETO"], env={"VALOR_ENV": "p#ss w$rd", "PATH": "/usr/bin"}, capture_output=True, text=True)
            self.assertEqual(r.returncode, 0, r.stderr)
            self.assertEqual(php_lee(archivo.read_text())["SECRETO"], "p#ss w$rd")
            self.assertEqual(subprocess.run([sys.executable, str(DESPLEGAR / "poner_env.py")], capture_output=True).returncode, 2)


if __name__ == "__main__":
    unittest.main()
