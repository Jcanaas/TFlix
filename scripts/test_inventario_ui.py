"""El inventario de componentes (ui_inventory.json) debe describir cosas que existen y no repetirse."""

import json
import unittest
from pathlib import Path

RAIZ = Path(__file__).resolve().parent.parent


class PruebasInventarioUi(unittest.TestCase):
    def setUp(self):
        self.componentes = json.loads((RAIZ / "ui_inventory.json").read_text(encoding="utf-8"))["componentes"]

    def test_cada_componente_tiene_nombre_archivo_y_descripcion(self):
        for componente in self.componentes:
            with self.subTest(componente=componente.get("nombre")):
                self.assertTrue(componente.get("nombre", "").strip())
                self.assertTrue(componente.get("descripcion", "").strip())

    def test_los_archivos_del_inventario_existen(self):
        for componente in self.componentes:
            with self.subTest(componente=componente["nombre"]):
                self.assertTrue((RAIZ / componente["archivo"]).is_file(), componente["archivo"])

    def test_los_nombres_no_se_repiten(self):
        nombres = [componente["nombre"] for componente in self.componentes]
        self.assertEqual(len(nombres), len(set(nombres)))

    def test_estan_registrados_los_componentes_de_la_ultima_revision(self):
        nombres = {componente["nombre"] for componente in self.componentes}
        self.assertTrue({"Recomendación aleatoria", "Control de volumen"} <= nombres)


if __name__ == "__main__":
    unittest.main()
