# Catálogo en SQLite (export)

Contenido de `export.zip` (cifrado con AES-256, contraseña `1234`), ya extraído y
verificado por CRC. Son **4 bases SQLite de solo lectura** que se sirven como
archivos estáticos desde GitHub: **no hay servidor, ni PHP, ni API**.

| Archivo | Tabla | Filas | Qué contiene |
|---|---|---|---|
| `meta.db` | `content_index` | 16.643 | id TMDb, título, sinopsis (`overview`), póster, géneros, año, rating |
| `meta.db` | `recent_episodes` | 126.098 | nombre y fecha de capítulos |
| `meta.db` | `content_fts` | 16.707 | índice FTS5 de búsqueda |
| `enlaces_movies.db` | `content_enlaces` | 53.885 | enlaces de películas (`season=-1`) |
| `enlaces_series_a-m.db` | `content_enlaces` | 148.892 | enlaces de series A–M |
| `enlaces_series_n-z.db` | `content_enlaces` | 91.478 | enlaces de series N–Z |

`content_enlaces(content_id TEXT, content_type TEXT, season INT, episode INT,
name TEXT, url TEXT, type TEXT)`.

## Índices derivados (generados, no editar a mano)

Generados con `tool/build_from_db.php` desde las 4 BD:

- `catalog-index.json` — índice ligero de navegación (3 MB).
- `sinopsis.json` — mapa `id -> sinopsis`. `meta.db` trae `overview` **vacío en
  las 4.235 series**, así que se completó con TMDb en tiempo de build
  (3.925/4.193 series del `series.json`). En runtime no se llama a TMDb.
- `episode-names.json` — nombres de capítulo que no son `Episodio N`.
- `db-index.json` — `content_id -> archivo .db` que tiene sus enlaces. Permite
  descargar **solo** la BD necesaria al abrir una ficha.
- `version.json` — versión del export y fecha de generación.

## Visor web (sin hosting)

`https://andresvpn.github.io/app/catalogo/`

Abre las `.db` **directamente en el navegador** con SQLite compilado a WASM
(`sql-wasm.js` + `sql-wasm.wasm`, vendorizados: sin CDN externo). Muestra la
sinopsis de las series y los capítulos dentro de un contenedor de altura fija
con scroll vertical (una temporada de 200–366 capítulos no estira la página).

## Regenerar desde los JSON (flujo automático)

`tools/json_to_sqlite.php` convierte `peliculas.json` + `series.json` en estas
4 BD. El workflow `.github/workflows/json-to-sqlite.yml` lo ejecuta en GitHub
Actions **sin ningún servidor** cuando cambian los JSON (o a mano desde el
panel administrativo) y publica el resultado en `db/` y en el visor de
`gh-pages/catalogo/`.

```bash
php -d memory_limit=1G tools/json_to_sqlite.php \
    peliculas.json series.json ./salida ./db   # 4º arg = BD anteriores
```

El 4º argumento activa la **fusión**: las filas cuyo `content_id` ya no
aparece en los JSON se conservan (enlaces de scraping anterior). Para los IDs
que sí están en el JSON manda el JSON, así que editar o borrar enlaces desde
el panel tiene efecto.

Desde el **panel administrativo** (pestaña GitHub → «Publicar catálogo en
SQLite»): seleccionás los 2 JSON de tu PC, el panel los sube con la API de
Contents (hasta 100 MB) y Actions genera el SQL. No hay backend ni hosting.

## Regenerar los índices sueltos (legacy)

```bash
php tool/build_from_db.php ./db ./build/db

# 3) sinopsis de series (una sola vez, TMDb) y merge en series.json
node tool/enrich_catalog.mjs series.json tmdb_overviews.json \
     build/db/db-overviews.json series.new.json build/db/sinopsis.json
```

Los archivos `.db` se suben tal cual; el visor los consulta con SQL en el
cliente. `series.json` de la rama `main` está enriquecido con `overview` para
que la app Flutter muestre la sinopsis sin necesidad de ningún servicio.
