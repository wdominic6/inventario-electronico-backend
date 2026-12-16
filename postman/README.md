# Colección Postman de la API

## Requisitos

Desde la carpeta `infra`, levantar Docker y preparar los datos semilla:

```powershell
docker compose up -d
docker compose exec backend php artisan migrate:fresh --seed
```

En Postman importar:

1. `Inventario-API.postman_collection.json`
2. `Inventario-Local.postman_environment.json`

Seleccionar el ambiente **Inventario - Local Docker** y ejecutar la colección
completa con Collection Runner.

## Orden de ejecución

La colección está organizada en 12 carpetas (`00` a `11`) para ejecutarse en este orden:

1. `00 - Health` y `01 - Autenticación`: Health check y login de administrador, ventas y almacén.
2. `02 - Catálogo` y `03 - Sucursales y ubicaciones`: CRUD base del catálogo, sucursales y estanterías.
3. `04 - Stock y movimientos` y `05 - Alertas y reportes`: consultas multi-sucursal, entradas/salidas/traslados, alertas, dashboard, rotación y Kardex.
4. `06 - Usuarios y auditoría` y `07 - Casos negativos`: gestión RBAC, bitácora y pruebas `401`, `403`, `404`, `422`.
5. `08 - Transferencias por estados (H8)`: solicitud (`Pendiente`), despacho (`En Transito`), recepción (`Recibida Completa`), cancelación y control RBAC.
6. `09 - Comunicación Interna (Incremento)`: resumen, creación de hilos por rol, respuestas y cambio de estado.
7. `10 - Sprint 3 (Proveedores, ABC y Exportación)`: CRUD referencial `/api/suppliers`, modelo ABC valorizado (`criterion=value`), salud de inventario y descargas CSV UTF-8 BOM (`/api/reports/export/*`).
8. `11 - Cierre de sesión`: revocación del token de administrador (`POST /api/auth/logout`).

Los scripts guardan automáticamente los tokens e identificadores semilla en las
variables del ambiente. Los registros creados por la colección usan valores
basados en `{{$timestamp}}` para evitar conflictos de unicidad.

## Cobertura

La colección cubre los Sprints 1, 2 y 3 completos:

- Autenticación Laravel Sanctum 4.0 y control RBAC.
- Catálogo de categorías, productos y directorio referencial de proveedores.
- Sucursales y ubicaciones físicas.
- Consulta multicriterio de stock, entradas, salidas, traslados inmediatos y transferencias por estados (`H8`).
- Alertas, dashboard analítico (`stock_health_rate`), rotación ABC valorizada global, Kardex y exportación CSV UTF-8 BOM.
- Comunicación interna entre roles.
- Usuarios, auditoría y casos negativos (`401`, `403`, `404`, `409`, `422`).

El tiempo máximo de respuesta se valida en el evento de colección con un umbral
de 2 segundos.
