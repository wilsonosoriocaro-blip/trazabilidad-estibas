# Máquinas y producción por máquina

Cada tanda de etiquetas de caja dice en qué máquina se producen sus cajas. Así, cada caja que se lee por su QR dice también su máquina, y se puede ver cuánto produjo cada una.

## Maestro de máquinas

La pantalla está en **Administración → Máquinas** y la usan los roles con el permiso `machines.manage`:

- Administrador del sistema
- Supervisor de producción

Desde ahí se crea una máquina, se le cambia el nombre o el orden, y se desactiva o reactiva. Las máquinas no se borran: una tanda ya generada conserva la suya aunque después la desactiven. Los nombres no se repiten, sin importar mayúsculas. Cada cambio queda en Auditoría, tipo "Máquinas".

La lista arranca con las máquinas de planta, en este orden: Raumak, Kilo, FL 1, FL 2, Tepack Dulces y FL 3.

## Al generar etiquetas de caja

En **Etiquetas de caja**, después de consultar la OF, el formulario pide la **Máquina** antes de generar. Es obligatoria y solo ofrece las activas. Al consultar otra OF se vuelve a pedir, para que no quede la de la orden anterior por descuido.

- La máquina se guarda en la tanda (`box_label_batches.machine_id`). La tanda no admite cambios, así que la máquina tampoco cambia después de generada.
- El QR no cambia: sigue llevando solo el token de la caja. Al leerlo, la aplicación encuentra la caja, su tanda y de ahí la máquina, igual que hoy encuentra la OF y el lote. Los lectores y las PDA no necesitan ningún ajuste.
- La etiqueta impresa tampoco cambia: la máquina no se imprime.
- El evento de trazabilidad `box_labels.generated` lleva en `context` el id y el nombre de la máquina de ese momento.
- El historial de tandas de la OF muestra la máquina de cada una.
- Las tandas generadas antes de este cambio quedan "Sin máquina".

## Producción por máquina

En **Producción → Producción por máquina**, para quien puede ver las estibas (`pallets.view`). Logística no la ve, porque muestra conteos de cajas y su conteo es ciego.

Se escoge un rango de fechas (por defecto los últimos 7 días) y muestra, por máquina:

| Columna | Qué cuenta |
|---|---|
| Tandas y etiquetas generadas | Tandas generadas en esas fechas y la suma de sus etiquetas |
| Cajas contadas | Cajas leídas en una estiba en esas fechas, por la hora de la lectura. Las anuladas no suman |
| Unidades | Cajas contadas por las unidades por caja de su tanda |
| Cajas anuladas | Cajas de esas lecturas que después se anularon |

Debajo, el detalle de cajas contadas por máquina y OF, con el producto.

Solo se cuentan cajas leídas por su QR (a mano, con PDA o con el lector fijo): esas quedan amarradas a su etiqueta. Un evento del sensor que no trae el QR de una caja no se puede asignar a una máquina.

## Despliegue

1. `php artisan migrate`. Crea la tabla, carga las seis máquinas y agrega la columna a las tandas.
2. `php artisan db:seed --class=RolesAndPermissionsSeeder`, que crea el permiso `machines.manage`.

## Pruebas

`MachinesTest` (4): las máquinas de planta en su orden; el supervisor crea, renombra y desactiva sin repetir nombres, queda en Auditoría y el operario no puede; generar pide una máquina activa, la tanda y la bitácora la guardan, el QR y el ZPL no cambian, al consultar otra OF se vuelve a pedir y una desactivada no se ofrece ni se acepta; el reporte cuenta etiquetas, cajas contadas, unidades y anuladas por máquina, "Sin máquina" para las tandas viejas, el detalle por OF, el filtro de fechas y el permiso.
