# SIDEANFECA

Sistema de Directorios de la Asociación Nacional de Facultades y Escuelas de Contaduría y Administración (ANFECA). Desarrollado por el CIFCA, FCA UNAM.

Registra las instituciones afiliadas y observadoras, las personas que ocupan cargos y los puestos de los directorios (Consejo Nacional Directivo, Consejos Regionales, Coordinaciones Nacionales e Instituciones). Genera los directorios que se publican en el sitio de ANFECA y se exportan a CSV.

## Qué hace

| Módulo | Pantallas |
|---|---|
| Inicio | Saludo, contadores, **Por atender** (puestos vacantes, instituciones sin titular, personas sin correo visible) y la actividad reciente: de todos para el superadministrador, la propia para los demás. |
| Acceso | Inicio de sesión, recuperación de contraseña por correo y **Cambiar contraseña**. |
| Catálogos | Zonas regionales, coordinaciones nacionales, cargos, puestos y grados académicos. |
| Instituciones y organizaciones | Registro, consulta, historial de razón social y de participación, desactivar y borrar. |
| Personas | Registro con sus designaciones, ficha, edición (incluidas sus designaciones), borrar u ocultar, personas ocultas y cancelación ARCO. |
| Directorios | **Ordenar puestos** de cada directorio y **Consultar directorios** por año, con copiar correos y exportar a CSV. |
| Usuarios | Cuentas (solo superadministrador): nueva, editar, activar y desactivar. La CURP es obligatoria y solo la ve el sistema. |
| Bitácora | Completa (solo superadministrador) y **Mi actividad** (cualquier cuenta), con filtros y CSV. Solo se consulta. |

Términos que se usan en todo el sistema:

- **Cargo:** el catálogo (Presidente/Presidenta, Director/Directora…).
- **Puesto:** un cargo en un ámbito: nacional, de una coordinación, de una zona, de una institución o de una organización (por ejemplo, Director General de CACECA).
- **Designación:** una persona en un puesto, desde una fecha y, cuando lo deja, hasta otra.

## Tecnologías

- PHP 8.4 o posterior y Laravel 13
- PostgreSQL 18 (el esquema usa la extensión `btree_gist`)
- Vite y Tailwind para estilos; Vue.js solo en partes interactivas
- Probado en AlmaLinux 10 con Apache

## Instalación desde cero

Todos los comandos se corren en la carpeta del proyecto.

1. **Dependencias de PHP y de JavaScript.**

   ```bash
   composer install
   npm install
   npm run build
   ```

2. **Configuración.** Copia el archivo de ejemplo y genera la llave de la aplicación.

   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

   En `.env` escribe los datos de PostgreSQL: `DB_DATABASE`, `DB_USERNAME` y `DB_PASSWORD`. El usuario de la base debe ser dueño de la base (lo necesita para crear la extensión `btree_gist`).

   Escribe también `APP_URL` con la dirección con la que se entra al sistema (en el servidor oficial, su dirección definitiva; en una máquina de práctica puede quedarse en `http://localhost`). Los enlaces de recuperación de contraseña que se envían por correo se arman siempre con ella, nunca con la dirección que diga el navegador, para que nadie pueda desviarlos a un sitio falso.

3. **Esquema de la base de datos.** La migración carga `database/sql/esquema_sideanfeca.sql` completo (tablas, funciones y triggers).

   ```bash
   php artisan migrate
   ```

4. **Datos de instalación.** Privilegios y roles, zonas regionales, entidades federativas, coordinaciones nacionales, grados académicos, cargos base y los puestos de los tres directorios con su orden.

   ```bash
   php artisan db:seed
   ```

5. **Municipios y colonias.** Descarga el catálogo oficial de Correos de México (`CPdescarga.txt`), guárdalo en `storage/app/catalogos/` e impórtalo. El archivo no se sube al repositorio.

   ```bash
   php artisan catalogos:importar-correos --limite=500
   php artisan catalogos:importar-correos
   ```

   La primera línea es una prueba con 500 filas; la segunda importa todo.

   Con las colonias ya cargadas, registra CACECA (necesita su colonia) y liga su puesto Director General:

   ```bash
   php artisan db:seed --class=OrganizacionesSeeder
   php artisan db:seed --class=PuestosDirectoriosSeeder
   ```

   Los seeders son para **instalar**: nunca modifican lo que ya existe. En cuanto hay una cuenta de usuario (después del paso 6), los de cargos, organizaciones y puestos de los directorios ya no hacen nada, y las coordinaciones solo se cargan si no hay ninguna. A partir de ahí, todo cambio a los catálogos (incluida una reestructuración de ANFECA) se hace desde las pantallas del sistema, para que quede en la bitácora.

6. **Primer superadministrador.** Solo funciona si todavía no existe ninguna cuenta. Pide los datos uno por uno y la contraseña oculta.

   ```bash
   php artisan sideanfeca:crear-superadmin
   ```

   Las contraseñas de todas las cuentas deben tener al menos 8 caracteres, una mayúscula, un número y un carácter especial.

## Pruebas

Las pruebas corren en una base aparte (`sideanfeca_testing`), nunca en la base de trabajo. `tests/TestCase.php` las detiene si la base no termina en `_testing`.

Preparación, una sola vez:

```bash
sudo -u postgres createdb -O USUARIO_DE_LA_BASE sideanfeca_testing
cp .env .env.testing
```

En `.env.testing` cambia solo `APP_ENV=testing` y `DB_DATABASE=sideanfeca_testing`. Después:

```bash
php artisan config:show database.connections.pgsql.database --env=testing
php artisan migrate --env=testing --force
```

El primer comando debe mostrar `sideanfeca_testing`. Para correr las pruebas:

```bash
php artisan test
```

Cada prueba corre dentro de una transacción que se deshace al terminar, así que la base de pruebas queda vacía.

Antes de cada entrega, revisa también las dependencias y el formato del código:

```bash
composer audit
npm audit
vendor/bin/pint --test app tests routes database
```

(`app/Console/Commands/ImportarCatalogoCorreos.php` se deja con su formato original.)

## Actualizar una instalación que ya funciona

Después de traer cambios (`git pull`):

```bash
composer install
npm install
npm run build
php artisan migrate
php artisan optimize:clear
```

`php artisan migrate` solo aplica las migraciones nuevas; el esquema original nunca se modifica, los cambios llegan como migraciones nuevas en `database/migrations/`.

## Antes de pasar al servidor oficial

En el `.env` del servidor oficial cambia estos valores (en la máquina de práctica se quedan como están):

| Variable | Valor | Por qué |
|---|---|---|
| `APP_ENV` | `production` | Indica que es el sistema real. |
| `APP_DEBUG` | `false` | Si algo falla, la persona ve un mensaje general y no el código ni los datos internos. |
| `APP_URL` | la dirección definitiva, con `https://` | Con ella se arman los enlaces de recuperación. |
| `LOG_LEVEL` | `warning` | El registro solo guarda avisos y errores. |
| `SESSION_SECURE_COOKIE` | `true` | La sesión solo viaja por HTTPS. Ponlo únicamente cuando el sitio ya tenga HTTPS, o no se podrá iniciar sesión. |

Después de cambiarlos:

```bash
php artisan optimize:clear
php artisan config:cache
```

### El servidor también se protege

Lo que el sistema ya hace solo: límites de intentos al entrar (por correo y por computadora), al pedir enlaces de recuperación y al cambiar la contraseña; encabezados de seguridad en todas las pantallas (y HSTS en cuanto el sitio va por HTTPS); el enlace de recuperación se envía después de responder, para no revelar qué correos existen. Lo que le toca al servidor:

| Qué | Cómo | Por qué |
|---|---|---|
| La raíz del sitio es `public/` | En Apache, `DocumentRoot` apunta a `…/sideanfeca/public`, nunca a la carpeta del proyecto. | Así nadie puede descargar `.env`, el código ni los registros. |
| No anunciar versiones | En `php.ini`: `expose_php = Off`. En Apache: `ServerTokens Prod` y `ServerSignature Off`. | Quien ataca no sabe qué versión buscar. |
| HTTPS | Certificado instalado y redirección de `http://` a `https://`; luego `SESSION_SECURE_COOKIE=true`. | Las contraseñas y la sesión viajan cifradas. |
| Usuario de la base propio | El `.env` usa un usuario de PostgreSQL solo para el sistema, que no sea `postgres` ni superusuario. | Si algo fallara, ese usuario no puede tocar otras bases ni el servidor. |
| Permisos de archivos | `.env` con permisos `640`; solo `storage/` y `bootstrap/cache/` con escritura para Apache. | Nadie más lee las claves ni cambia el código. |
| Si hay un balanceador o proxy | Configurar en Laravel las IP de confianza (`trustProxies`). | Si no, todas las personas parecen venir de la misma IP y los límites por computadora bloquearían a todos. |
| Respaldos | Respaldo diario de la base (`pg_dump`) guardado fuera del servidor. | Para recuperar la información ante una falla o un ataque. |

## Dónde está cada cosa

| Qué | Dónde |
|---|---|
| Direcciones de las pantallas, cada una con su alias (`route('login')`) | `routes/web.php` |
| Tareas programadas | `routes/console.php` |
| Controladores: reciben la petición y eligen la vista | `app/Http/Controllers/` |
| Validación de formularios | `app/Http/Requests/` |
| Lógica de cada proceso (llamadas a las funciones SQL, bitácora, contadores) | `app/Services/` |
| Modelos de las tablas | `app/Models/` |
| Reglas de validación propias | `app/Rules/` |
| Funciones de ayuda, como `imagen('logo')` | `app/helpers.php` |
| Configuración propia (imágenes, enlaces legales) | `config/sideanfeca.php` |
| Layouts (`admin` y `publico`) | `resources/views/layouts/` |
| Piezas reutilizables (header, menú, footer, campos, íconos) | `resources/views/components/` |
| Pantallas, una carpeta por módulo (`personas/`, `directorios/`, `usuarios/`, `bitacora/`…) | `resources/views/` |
| Componentes de Vue (solo en las partes interactivas: filas de designación y orden de puestos) | `resources/js/components/` |
| Esquema base y sus cambios (migraciones nuevas) | `database/sql/esquema_sideanfeca.sql`, `database/migrations/` |
| Datos de instalación | `database/seeders/` |
| Colores y estilos que se usan en todas las pantallas (títulos, subtítulos, enlaces) | `resources/css/style.css` |
| Estilos de cada pieza y de cada pantalla | `resources/css/componentes/`, `resources/css/layouts/`, `resources/css/paginas/` |
| JavaScript, dividido por función | `resources/js/modulos/` |
| Pruebas | `tests/Feature/`, con ayudas en `tests/Support/` |

Regla de diseño: nunca usar líneas de acento arriba ni a los lados de las tarjetas.

### Cómo se trabaja en las pantallas de catálogo

Zonas, coordinaciones, cargos y grados académicos siguen el mismo patrón, para que se den los menos clics posibles:

- **Todo desde la lista.** Cada fila tiene sus acciones: Editar, Desactivar o Activar, y Borrar.
- **Nuevo y Editar se abren en una ventana** sobre la lista. Solo los registros con mucha información (personas, instituciones) tienen pantalla propia.
- **Borrar** pide el motivo. Si el registro tiene cosas relacionadas, el botón se ve gris y explica por qué no se puede y qué hacer.
- **Desactivar** pide confirmación; **activar** es un clic.
- Si el servidor rechaza los datos, la ventana se vuelve a abrir con lo escrito y el error arriba.
- La consulta (al dar clic en el nombre) es solo para ver lo relacionado, con su botón Editar.
- **Nombres sin repetirse:** se guardan como se escriben (respetando siglas), sin espacios de sobra, y se comparan sin importar mayúsculas, acentos ni espacios ("Presidente" = "PRESIDENTE" = "presidénte"; la ñ sí cuenta). Mientras se escribe, la casilla se marca en rojo y abajo dice cuál ya existe (`App\Support\TextoCatalogo`, `App\Rules\NoRepetidoEnCatalogo` y `resources/js/modulos/nombres-unicos.js`).

Piezas que se reutilizan: `resources/views/catalogos/_dialogo-borrar.blade.php`, `resources/js/modulos/dialogos.js` (abre y llena cada ventana con atributos `data-*`) y los botones `.accion` de `resources/css/componentes/botones.css`.

## Reglas para programar

- La lógica de negocio vive en la base de datos. Laravel llama a las funciones SQL y les pasa la cuenta que actúa.
- Nunca se escribe directo en `BITACORA`, `BITACORA_DETALLE` ni `LOG_ACCESO`: se usan `bitacora_registrar`, `bitacora_detalle_registrar` y `registrar_acceso`.
- Una acción, una línea en la bitácora, con sus cambios como detalles. Los datos personales (nombre, apellidos, CURP, género, correo y contactos) solo nombran el campo, sin su valor: la bitácora no se puede borrar y la cancelación ARCO exige borrar esos datos.
- Una persona oculta no aparece en ningún directorio ni CSV: su puesto se ve como «Vacante». Solo se publican los contactos marcados como visibles.
- Las cuentas, las instituciones y la bitácora no se borran.
- Una rama por módulo (`feature/m1-autenticacion`, etc.); `main` siempre funciona.
