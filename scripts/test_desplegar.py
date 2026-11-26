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
import preparar_datos  # noqa: E402,F401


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

    def test_importar_copia_solo_lo_que_tiene_valor_y_no_pisa(self):
        origen = "TMDB_API_KEY=abc123\nOPENSUBTITLES_PASSWORD='p#ss w$rd'\nOPENSUBTITLES_USERNAME=\nOTRA=zzz\nTFLIX_SUPERADMIN_EMAIL=\"yo@example.com\"\n"
        destino = "TMDB_API_KEY=\nTFLIX_SUPERADMIN_EMAIL=ya@example.com\nOPENSUBTITLES_USERNAME=\n"
        resultado = poner_env.importar(destino, origen, ["TMDB_API_KEY", "OPENSUBTITLES_PASSWORD", "OPENSUBTITLES_USERNAME", "TFLIX_SUPERADMIN_EMAIL"])
        leidas = php_lee(resultado)
        self.assertEqual(leidas["TMDB_API_KEY"], "abc123")
        self.assertEqual(leidas["OPENSUBTITLES_PASSWORD"], "p#ss w$rd")
        self.assertEqual(leidas["OPENSUBTITLES_USERNAME"], "", "una clave vacía en el origen no se copia")
        self.assertEqual(leidas["TFLIX_SUPERADMIN_EMAIL"], "ya@example.com", "no pisa lo que ya estaba configurado")
        self.assertNotIn("OTRA", leidas, "solo las claves pedidas")

    def test_importar_por_linea_de_comandos(self):
        with tempfile.TemporaryDirectory() as d:
            destino, origen = Path(d) / "destino.env", Path(d) / "origen.env"
            destino.write_text("TMDB_API_KEY=\n")
            origen.write_text("TMDB_API_KEY=clave-real\n")
            r = subprocess.run([sys.executable, str(DESPLEGAR / "poner_env.py"), str(destino), "--importar", str(origen), "TMDB_API_KEY"], capture_output=True, text=True)
            self.assertEqual(r.returncode, 0, r.stderr)
            self.assertEqual(php_lee(destino.read_text())["TMDB_API_KEY"], "clave-real")


class PruebasKit(unittest.TestCase):
    def leer(self, nombre):
        return (DESPLEGAR / nombre).read_text()

    def test_los_scripts_tienen_sintaxis_valida_y_modo_estricto(self):
        for nombre in ("desplegar.sh", "servidor.sh"):
            self.assertEqual(subprocess.run(["bash", "-n", str(DESPLEGAR / nombre)]).returncode, 0, nombre)
            self.assertIn("set -euo pipefail", self.leer(nombre))
            self.assertTrue((DESPLEGAR / nombre).stat().st_mode & 0o111, f"{nombre} debe ser ejecutable")

    def test_la_contrasena_nunca_pasa_por_los_scripts(self):
        for nombre in ("desplegar.sh", "servidor.sh"):
            texto = self.leer(nombre).lower()
            for prohibido in ("sshpass", "passwd:", 'password="'):
                self.assertNotIn(prohibido, texto, f"{nombre}: {prohibido}")

    def test_las_plantillas_se_rellenan_sin_dejar_marcas(self):
        valores = {"{{DOMINIO}}": "tflix.es", "{{DOMINIOS}}": "tflix.es www.tflix.es", "{{RUTA}}": "/var/www/tflix", "{{PHP_SOCK}}": "/run/php/tflix.sock"}
        for plantilla in DESPLEGAR.glob("*.plantilla"):
            texto = plantilla.read_text()
            for marca, valor in valores.items():
                texto = texto.replace(marca, valor)
            self.assertNotIn("{{", texto, plantilla.name)

    def test_nginx_con_https_es_estricto_y_compatible_con_debian_12(self):
        https = self.leer("nginx-https.conf.plantilla")
        app = self.leer("nginx-aplicacion.conf.plantilla")
        self.assertIn("Strict-Transport-Security", https)
        self.assertIn("listen 443 ssl http2;", https, "nginx 1.22 (Debian 12) no conoce «http2 on»")
        self.assertNotIn("http2 on", https)
        self.assertIn("return 301 https://{{DOMINIO}}$request_uri", https)
        self.assertIn("TLSv1.3", https)
        self.assertNotIn("TLSv1 ", https)
        self.assertIn(r"location ~ /\.(?!well-known) { deny all; }", app)
        self.assertIn(r"location ~ \.php$ { return 404; }", app, "solo index.php se ejecuta")
        self.assertIn("try_files $uri /index.php?$query_string;", app)
        self.assertIn("fastcgi_buffering off;", app, "el vídeo pasa por PHP sin búferes")
        self.assertIn("fastcgi_param SCRIPT_NAME /index.php;", app)

    def test_los_limites_de_subida_de_nginx_y_php_cuadran(self):
        self.assertIn("client_max_body_size 24m;", self.leer("nginx-aplicacion.conf.plantilla"))
        fpm = self.leer("php-fpm-tflix.conf.plantilla")
        self.assertIn("post_max_size] = 24M", fpm)
        self.assertIn("upload_max_filesize] = 12M", fpm, "el banner admite 10 MB")
        self.assertIn("display_errors] = off", fpm)

    def test_el_servidor_conserva_las_dependencias_de_ejecucion_de_node(self):
        import json
        texto = self.leer("servidor.sh")
        self.assertNotIn("rm -rf node_modules", texto, "search.mjs necesita undici en producción")
        self.assertIn("npm prune --omit=dev", texto)
        dependencias = json.load(open(RAIZ / "backend" / "package.json"))["dependencies"]
        self.assertIn("undici", dependencias)

    def test_el_php_por_defecto_es_el_elegido(self):
        t = self.leer("servidor.sh")
        self.assertIn('update-alternatives --set php "/usr/bin/php$php_ver"', t)
        self.assertLess(t.index("update-alternatives --set php"), t.index("composer install"))

    def test_si_caddy_ocupa_el_443_tflix_va_detras_de_el(self):
        t = self.leer("servidor.sh")
        self.assertIn('"caddy"', t)
        self.assertIn("caddy validate", t)
        self.assertLess(t.index("caddy validate"), t.index('cat /tmp/Caddyfile.tflix > "$caddyfile"'), "se valida antes de tocar el original")
        self.assertIn("listen 127.0.0.1:8081", self.leer("nginx-interno.conf.plantilla"))
        self.assertIn("reverse_proxy 127.0.0.1:8081", self.leer("caddy-tflix.plantilla"))

    def test_rsync_no_sube_secretos_ni_datos_ni_dependencias(self):
        texto = self.leer("desplegar.sh")
        for excluido in ("/.git/", "/backend/.env'", "/backend/vendor/", "/backend/node_modules/", "/backend/storage/", "/backend/database/*.sqlite*", "/copias/", "/backend/streaming/.env.motor"):
            self.assertIn(f"--exclude='{excluido.rstrip(chr(39))}'", texto, excluido)

    def test_las_claves_que_viajan_son_las_que_el_servidor_importa(self):
        import re
        enviadas = set(re.search(r"grep -E '\^\(([A-Z_|]+)\)=\.'", self.leer("desplegar.sh")).group(1).split("|"))
        importadas = set(re.search(r'--importar "\$claves" ([A-Z_ ]+)\n', self.leer("servidor.sh")).group(1).split())
        self.assertEqual(enviadas, importadas)
        self.assertNotIn("APP_KEY", enviadas, "la clave de la aplicación se genera en el servidor")

    def test_no_hay_tuberias_con_grep_q_que_fallen_con_pipefail(self):
        import re
        # «cmd | grep -q» + set -o pipefail: grep sale al primer acierto, cmd recibe SIGPIPE y la tubería "falla" aunque haya acierto.
        # (Ya nos pasó: el script no encontraba PHP 8.4 estando disponible.)
        for nombre in ("servidor.sh", "desplegar.sh", "restaurar_datos.sh", "migrar_datos.sh"):
            texto = self.leer(nombre)
            self.assertIsNone(re.search(r"\|\s*grep\s+-[a-z]*q", texto), f"{nombre}: usa una tubería con grep -q")

    def test_el_orden_de_los_pasos_del_servidor_es_seguro(self):
        s = self.leer("servidor.sh")
        pos = lambda texto: s.index(texto)
        self.assertLess(pos("copia_seguridad.py copiar"), pos("php artisan migrate --force"), "copia antes de migrar")
        self.assertLess(pos("php artisan config:clear"), pos("composer install"))
        self.assertLess(pos('ufw allow "$puerto_ssh/tcp"'), pos("ufw --force enable"), "primero SSH, luego el cortafuegos")
        self.assertLess(pos("nginx-http.conf.plantilla"), pos("certbot certonly"), "HTTP antes de pedir el certificado")
        self.assertLess(pos("certbot certonly"), pos("nginx-https.conf.plantilla"), "HTTPS solo con certificado")
        self.assertLess(pos("apt-get install -y -qq ca-certificates"), pos('apt-get install -y -qq "${paquetes_php[@]}"'))
        self.assertLess(pos("php_ver=$elegida"), pos('apt-get install -y -qq "${paquetes_php[@]}"'), "la versión se elige antes de instalar")
        self.assertIn("for candidata in", s, "si no hay 8.5 se usa 8.4")
        self.assertNotIn('"php$php_ver-opcache" >', s, "opcache no es un paquete aparte desde PHP 8.5: solo se instala si existe")
        self.assertIn('paquete_existe "php$php_ver-opcache"', s)
        self.assertNotIn("8.3", s.split("php_ver=$elegida")[0].split("paso \"Instalando paquetes")[1], "el proyecto no funciona con PHP 8.3")
        self.assertLess(pos("Comprobando que los puertos 80 y 443"), pos('renderizar "$kit/nginx-http.conf.plantilla"'), "se avisa si otro programa usa el 80 o el 443")
        self.assertIn("--deploy-hook", s, "la renovación recarga nginx")
        self.assertIn("APP_DEBUG false", s)
        self.assertIn("SESSION_SECURE_COOKIE true", s)
        self.assertNotIn("route:cache", s, "web.php usa cierres y no admite route:cache")


class PruebasDatos(unittest.TestCase):
    def montar(self, raiz: Path) -> Path:
        import sqlite3
        backend = raiz / "backend"
        (backend / "database").mkdir(parents=True)
        perfiles = backend / "storage/app/private/perfiles"
        perfiles.mkdir(parents=True)
        for nombre in ("ana.png", "beto.gif", "huerfana.png"):
            (perfiles / nombre).write_bytes(nombre.encode())
        b = sqlite3.connect(backend / "database/database.sqlite")
        b.executescript("""
            PRAGMA foreign_keys = ON;
            CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT, rol TEXT, avatar TEXT, banner TEXT);
            CREATE TABLE resenas (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE, texto TEXT);
            CREATE TABLE sessions (id TEXT, user_id INTEGER);
            CREATE TABLE cache (key TEXT, value TEXT);
            INSERT INTO users VALUES (1, 'Ana', 'ana@example.com', 'usuario', 'perfiles/ana.png', NULL);
            INSERT INTO users VALUES (2, 'Beto', 'Beto@Example.com', 'admin', NULL, 'perfiles/beto.gif');
            INSERT INTO users VALUES (3, 'Prueba', 'prueba@example.com', 'usuario', NULL, NULL);
            INSERT INTO resenas VALUES (1, 1, 'de Ana'), (2, 3, 'de Prueba');
            INSERT INTO sessions VALUES ('s', 1);
            INSERT INTO cache VALUES ('k', 'v');
        """)
        b.commit(); b.close()
        return backend

    def test_el_paquete_lleva_lo_justo_y_excluye_las_cuentas_pedidas(self):
        import sqlite3, tarfile
        import preparar_datos
        with tempfile.TemporaryDirectory() as d:
            backend = self.montar(Path(d))
            salida = Path(d) / "salida" / "paquete.tar.gz"
            resumen = preparar_datos.preparar(backend, salida, ["PRUEBA@example.com"])
            self.assertEqual((resumen["usuarios"], resumen["excluidos"], resumen["imagenes"]), (2, 1, 2))
            self.assertEqual(salida.stat().st_mode & 0o777, 0o600)
            with tarfile.open(salida) as tar:
                nombres = sorted(m.name for m in tar.getmembers())
                self.assertEqual(nombres, ["datos/database.sqlite", "datos/manifiesto.json", "datos/perfiles/ana.png", "datos/perfiles/beto.gif"], "la imagen huérfana no viaja")
                tar.extract("datos/database.sqlite", Path(d) / "fuera", filter="data")
            b = sqlite3.connect(Path(d) / "fuera/datos/database.sqlite")
            self.assertEqual([f[0] for f in b.execute("SELECT name FROM users ORDER BY id")], ["Ana", "Beto"])
            self.assertEqual(b.execute("SELECT count(*) FROM resenas").fetchone()[0], 1, "las reseñas de la cuenta excluida se van con ella")
            self.assertEqual((b.execute("SELECT count(*) FROM sessions").fetchone()[0], b.execute("SELECT count(*) FROM cache").fetchone()[0]), (0, 0))
            # la base local no se toca
            origen = sqlite3.connect(backend / "database/database.sqlite")
            self.assertEqual((origen.execute("SELECT count(*) FROM users").fetchone()[0], origen.execute("SELECT count(*) FROM sessions").fetchone()[0]), (3, 1))

    def test_sin_exclusiones_viajan_todas_las_cuentas(self):
        import preparar_datos
        with tempfile.TemporaryDirectory() as d:
            resumen = preparar_datos.preparar(self.montar(Path(d)), Path(d) / "p.tar.gz", [])
            self.assertEqual((resumen["usuarios"], resumen["excluidos"]), (3, 0))

    def test_falla_con_claridad_si_no_hay_base(self):
        import preparar_datos
        with tempfile.TemporaryDirectory() as d:
            with self.assertRaises(SystemExit):
                preparar_datos.preparar(Path(d), Path(d) / "p.tar.gz", [])

    def test_los_scripts_de_migracion_son_validos_y_seguros(self):
        for nombre in ("migrar_datos.sh", "restaurar_datos.sh"):
            self.assertEqual(subprocess.run(["bash", "-n", str(DESPLEGAR / nombre)]).returncode, 0, nombre)
            texto = (DESPLEGAR / nombre).read_text()
            self.assertIn("set -euo pipefail", texto)
            self.assertNotIn("sshpass", texto)
        restaurar = (DESPLEGAR / "restaurar_datos.sh").read_text()
        self.assertLess(restaurar.index("copia_seguridad.py copiar"), restaurar.index("install -o www-data"), "copia de lo anterior antes de sustituir")
        self.assertLess(restaurar.index("manifiesto"), restaurar.index("php artisan down"), "se verifica el paquete antes de tocar nada")
        self.assertLess(restaurar.index("php artisan down"), restaurar.index("install -o www-data"))
        self.assertLess(restaurar.index("php artisan migrate --force"), restaurar.index("php artisan up --quiet\ntrap"))
        migrar = (DESPLEGAR / "migrar_datos.sh").read_text()
        self.assertIn('"si"', migrar, "pide confirmación antes de reemplazar la base del servidor")
        self.assertIn("rm -f /root/tflix-datos.tar.gz", migrar, "el paquete no se queda en el servidor")


if __name__ == "__main__":
    unittest.main()
