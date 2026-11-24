"""Pruebas de la copia de seguridad: copia, rotación, verificación y restauración aislada."""

from datetime import datetime, timedelta
from pathlib import Path
from types import SimpleNamespace
import io
import sqlite3
import tarfile
import tempfile
import unittest

from scripts import copia_seguridad as cs


def montar_backend(raiz: Path, motor: str = "sqlite") -> Path:
    backend = raiz / "backend"
    (backend / "database").mkdir(parents=True)
    (backend / "storage/app/private/perfiles").mkdir(parents=True)
    (backend / ".env").write_text(f"APP_KEY=secreto\nDB_CONNECTION={motor}\n")
    base = sqlite3.connect(backend / "database/database.sqlite")
    base.execute("create table users (id integer primary key, name text)")
    base.execute("insert into users (name) values ('Ana'), ('Beto')")
    base.commit()
    base.close()
    (backend / "storage/app/private/perfiles/a.png").write_bytes(b"\x89PNG-ana")
    (backend / "storage/app/private/perfiles/b.gif").write_bytes(b"GIF89a-beto")
    return backend


class PruebasCopiaSeguridad(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.raiz = Path(self.tmp.name)
        self.backend = montar_backend(self.raiz)
        self.copias = self.raiz / "copias"
        self.ahora = datetime(2026, 11, 24, 3, 0, 0)

    def tearDown(self):
        self.tmp.cleanup()

    def copiar(self, **extra):
        return cs.crear_copia(self.copias, backend=self.backend, ahora=extra.pop("ahora", self.ahora), **extra)

    def test_copia_y_restauracion_aislada_recuperan_base_e_imagenes(self):
        archivo = self.copiar()
        self.assertEqual(archivo.name, "tflix-copia-20261124-030000.tar.gz")
        self.assertEqual(archivo.stat().st_mode & 0o777, 0o600)
        self.assertEqual(self.copias.stat().st_mode & 0o777, 0o700)
        # Se altera la base original después de copiar: la restauración debe devolver el estado de la copia.
        viva = sqlite3.connect(self.backend / "database/database.sqlite")
        viva.execute("insert into users (name) values ('Nuevo')")
        viva.commit()
        viva.close()
        destino = self.raiz / "ensayo"
        resultado = cs.restaurar_ensayo(archivo, destino)
        self.assertEqual(resultado, {"motor": "sqlite", "imagenes": 2, "tablas": 1})
        restaurada = sqlite3.connect(destino / "base/database.sqlite")
        self.assertEqual([f[0] for f in restaurada.execute("select name from users order by id")], ["Ana", "Beto"])
        restaurada.close()
        self.assertEqual((destino / "imagenes/a.png").read_bytes(), b"\x89PNG-ana")
        self.assertEqual((destino / "imagenes/b.gif").read_bytes(), b"GIF89a-beto")
        # La instalación en marcha no se ha tocado.
        self.assertEqual((self.backend / "storage/app/private/perfiles/a.png").read_bytes(), b"\x89PNG-ana")

    def test_rotacion_conserva_las_ultimas_siete_y_no_toca_otros_ficheros(self):
        self.copias.mkdir()
        ajeno = self.copias / "notas.txt"
        ajeno.write_text("mío")
        parecido = self.copias / "tflix-copia-malo.tar.gz"
        parecido.write_text("no es una copia")
        for dia in range(9):
            self.copiar(ahora=self.ahora + timedelta(days=dia))
        nombres = sorted(p.name for p in self.copias.glob("tflix-copia-2*.tar.gz"))
        self.assertEqual(len(nombres), 7)
        self.assertEqual(nombres[0], "tflix-copia-20261126-030000.tar.gz")
        self.assertEqual(nombres[-1], "tflix-copia-20261202-030000.tar.gz")
        self.assertTrue(ajeno.exists() and parecido.exists())
        self.assertEqual(list(self.copias.glob("*.tmp")), [])

    def test_una_copia_alterada_o_dañada_no_se_acepta(self):
        archivo = self.copiar()
        with tarfile.open(archivo) as tar:
            miembros = {m.name: tar.extractfile(m).read() for m in tar.getmembers()}
        alterada = self.raiz / "alterada.tar.gz"
        with tarfile.open(alterada, "w:gz") as tar:
            for nombre, datos in miembros.items():
                if nombre == "imagenes/a.png":
                    datos = b"cambiado"
                info = tarfile.TarInfo(nombre)
                info.size = len(datos)
                tar.addfile(info, io.BytesIO(datos))
        with self.assertRaisesRegex(cs.ErrorCopia, "alterado"):
            cs.leer_copia(alterada)
        truncada = self.raiz / "truncada.tar.gz"
        truncada.write_bytes(archivo.read_bytes()[:50])
        with self.assertRaisesRegex(cs.ErrorCopia, "dañada"):
            cs.leer_copia(truncada)
        with self.assertRaisesRegex(cs.ErrorCopia, "No existe"):
            cs.leer_copia(self.raiz / "no-existe.tar.gz")

    def test_rechaza_entradas_con_rutas_peligrosas(self):
        malo = self.raiz / "malo.tar.gz"
        with tarfile.open(malo, "w:gz") as tar:
            info = tarfile.TarInfo("base/../../fuera.txt")
            info.size = 1
            tar.addfile(info, io.BytesIO(b"x"))
        with self.assertRaisesRegex(cs.ErrorCopia, "no permitida"):
            cs.leer_copia(malo)

    def test_no_restaura_sobre_un_directorio_con_contenido(self):
        archivo = self.copiar()
        ocupado = self.raiz / "ocupado"
        ocupado.mkdir()
        (ocupado / "algo").write_text("importante")
        with self.assertRaisesRegex(cs.ErrorCopia, "vacío"):
            cs.restaurar_ensayo(archivo, ocupado)
        self.assertEqual((ocupado / "algo").read_text(), "importante")

    def test_sin_imagenes_ni_conservar_valido(self):
        for p in (self.backend / "storage/app/private/perfiles").iterdir():
            p.unlink()
        resultado = cs.restaurar_ensayo(self.copiar(), self.raiz / "otro")
        self.assertEqual(resultado["imagenes"], 0)
        with self.assertRaisesRegex(cs.ErrorCopia, "al menos una"):
            self.copiar(conservar=0)
        with self.assertRaisesRegex(cs.ErrorCopia, "No existe la base"):
            (self.backend / "database/database.sqlite").unlink()
            self.copiar()

    def test_postgres_usa_pg_dump_y_prueba_la_restauracion_en_una_base_temporal(self):
        (self.backend / ".env").write_text("DB_CONNECTION=pgsql\nDB_USERNAME=tflix\nDB_DATABASE=tflix\nDB_PASSWORD=nunca-en-argumentos\n")
        ordenes = []

        def ejecutar(orden, **opciones):
            ordenes.append(orden)
            if "pg_dump" in orden:
                return SimpleNamespace(returncode=0, stdout=b"PGDMP-volcado", stderr=b"")
            return SimpleNamespace(returncode=0, stdout="7\n" if opciones.get("text") else b"", stderr=b"")

        archivo = self.copiar(ejecutar=ejecutar)
        self.assertEqual(ordenes[0], ["docker", "exec", "tflix-db", "pg_dump", "-U", "tflix", "-Fc", "tflix"])
        self.assertFalse(any("nunca-en-argumentos" in " ".join(o) for o in ordenes))
        ordenes.clear()
        resultado = cs.restaurar_ensayo(archivo, self.raiz / "pg", ejecutar)
        self.assertEqual(resultado, {"motor": "pgsql", "imagenes": 2, "tablas": 7})
        nombres = [" ".join(o) for o in ordenes]
        self.assertTrue(nombres[0].endswith("dropdb -U tflix --if-exists tflix_ensayo_restauracion"))
        self.assertTrue(nombres[-1].endswith("dropdb -U tflix --if-exists tflix_ensayo_restauracion"), "la base temporal se borra siempre")
        self.assertFalse(any(o[-1] == "tflix" and "dropdb" in o for o in ordenes), "nunca toca la base real")

    def test_postgres_sin_contenedor_falla_con_un_mensaje_claro(self):
        (self.backend / ".env").write_text("DB_CONNECTION=pgsql\n")
        with self.assertRaisesRegex(cs.ErrorCopia, "pg_dump falló"):
            self.copiar(ejecutar=lambda orden, **o: SimpleNamespace(returncode=1, stdout=b"", stderr=b"x"))
        self.assertFalse(self.copias.exists() and list(self.copias.glob("*.tar.gz")))

    def test_motor_no_admitido(self):
        (self.backend / ".env").write_text("DB_CONNECTION=mysql\n")
        with self.assertRaisesRegex(cs.ErrorCopia, "no admitido"):
            self.copiar()


if __name__ == "__main__":
    unittest.main()
