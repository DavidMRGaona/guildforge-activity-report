---
id: activity-report.panel.prepare
title: Preparar la memoria de actividades
summary: Cómo crear la memoria del año, traer las actividades de la web, repasarlas y escribir los textos y la firma.
category: association
audience: panel
order: 80
keywords: [memoria, memoria anual, informe anual, resumen del año, actividades del año, ejercicio, curso, generar, regenerar, repasar, corregir, ocultar, asistentes, voluntarios, socios, tramos de edad, edades, junta directiva, asamblea, subvención, subvencion, no se sabe, faltan actividades]
related: [activity-report.panel.close-and-present, core.panel.roles-and-permissions]
conditions:
  permissions:
    all: ['activity-report:activity-report.manage']
---
La memoria reúne lo que ha hecho la asociación en un ejercicio: eventos, torneos, campañas y partidas, con cuánta gente vino. La web pone lo que sabe y la junta lo repasa, corrige y completa. De ella salen dos ediciones, una para entidades externas y otra para socios.

Para todo hace falta el permiso **Gestionar las memorias de actividades**. Ningún rol lo recibe solo: lo da la administración en **Roles**.

## Cuándo hacerla

> [!IMPORTANT]
> Genera la definitiva unos días después de que acabe el periodo, no al día siguiente.

Hay actividades que tardan en darse por hechas. Si la web lleva las reservas del local, una reserva pasa a **Completada** un tiempo después de terminar: 24 horas, si nadie ha cambiado ese ajuste. Antes de eso no cuenta, y la memoria no lo avisa. Si el paso automático está desactivado, hay que marcarlas como completadas a mano antes de generar.

Mientras tanto puedes crearla y generarla las veces que quieras para ir viendo cómo queda.

## Crear la memoria

1. Abre **Memorias de actividades**, en **Asociación**, y pulsa **Crear memoria de actividades**.
2. Revisa el **Inicio del periodo** y el **Fin del periodo**. Se propone el último ejercicio que ha terminado. Si ya tiene memoria, o la web no tenía actividades en él, se propone el que está en curso. Y si el que está en curso también tiene la suya, el primero después de todas las memorias, aunque todavía no haya empezado.
3. Revisa el **Ejercicio**, que es el nombre que sale en el papel: "2026" o "Curso 2026-2027".
4. Pulsa **Crear**.

Dos memorias no pueden compartir ningún día. Si vuestro ejercicio no empieza en enero, cambia el mes una vez en los ajustes, como se explica al final.

## Traer las actividades

Pulsa **Generar**. Puede tardar unos minutos, y la página se actualiza sola al acabar. Entra lo que ya ha empezado, y lo que falta por celebrar solo se cuenta para avisar.

Después el botón se llama **Regenerar**. Úsalo cuando algo cambie en la web, o cuando un aviso lo pida. Nunca pisa lo que ha escrito la junta.

## Repasar las actividades

Están en pestañas: **Eventos**, **Torneos**, **Campañas** y **Partidas**. Hay tres más, y las dos primeras solo salen cuando tienen algo:

| Pestaña | Qué tiene |
|---|---|
| **Dentro de otra** | Lo que forma parte de un evento, como las partidas de unas jornadas. No suma aparte, porque esa gente ya cuenta en el evento |
| **No suman** | Lo que no cuenta, con el motivo de cada una |
| **Todas** | Todo, también lo oculto |

En el menú **⋯** de cada actividad está lo que se puede hacer con ella:

- **Corregir**: cambia el nombre, el lugar, los asistentes, los voluntarios, los precios o quién podía ir, y añade una descripción. Un campo en blanco usa el dato de la web. Si solo cambias el total de asistentes, el reparto queda en **Sin datos**.
- **Ocultar**: la quita de las dos ediciones sin borrarla. Si ocultas un evento, se oculta también lo que tiene dentro. **Volver a mostrar** lo deshace.
- **Mantener en la memoria**: para una actividad que ya no está en la web, porque se canceló, se borró o se ocultó. Vuelve a sumar con lo último que se supo. **Dejar de mantener** lo deshace.

Para que una actividad salga solo en una edición, ábrela con **Corregir** y marca la que quieras en **Sale en la edición**.

Lo que se hizo sin pasar por la web se añade con **Añadir actividad**. Después se puede cambiar con **Editar** o quitar con **Borrar**.

> [!WARNING]
> Si una actividad ya no está en la web y no la mantienes, su lugar se borra al regenerar, y la actividad entera al cerrar la memoria.

## 0 no es lo mismo que "No se sabe"

- **0** es un dato: se sabe que no vino nadie.
- **No se sabe** quiere decir que la web no tiene el dato. Pasa, por ejemplo, con un evento en el que nadie se apuntó por la web: puede que viniera mucha gente. No suma, y el resumen dice cuántas actividades faltan por contar.
- **Sin datos** son personas que sí vinieron, pero de las que no se sabe si eran socias ese día.

Si conoces la cifra, escríbela con **Corregir**. No pongas un 0 para que no quede en blanco: en el papel parecería que no vino nadie.

Las **Personas distintas** y los **Voluntarios distintos** son siempre un mínimo, por eso dicen "Al menos". A quien viene sin cuenta no se le puede distinguir de una vez a otra.

## Escribir los textos y la firma

1. En la página de la memoria, pulsa **Textos y firma**.
2. Escribe la **Introducción**. Si hay una por defecto en los ajustes, ya está puesta y puedes cambiarla.
3. Con **Añadir apartado**, cuenta lo que quieras además de las actividades, como la valoración del año. Cada uno puede salir en una edición o en las dos.
4. En **Firma**, pon los cargos que firman. El nombre se escribe a mano en el papel.
5. Pulsa **Guardar cambios**.

Evita nombrar a personas: la memoria se entrega fuera de la asociación y se guarda durante años.

## Qué significan los avisos

| Aviso | Qué hacer |
|---|---|
| **Regenera la memoria para contar bien a las personas distintas** | Has cambiado algo desde la última vez. Pulsa **Regenerar** cuando acabes de repasar |
| **El periodo ha cambiado desde la última vez que se generó** | Lo que ves es de otros días. Pulsa **Regenerar** |
| **Al generarla quedaban actividades por celebrar** | Regenérala cuando se hayan celebrado |
| **No se ha podido leer** algo | Lo que ya había se queda como estaba. Regenera más tarde |
| **Al generarla no respondían estos módulos** | Puede faltar lo que registran. Avisa a la administración de la web |
| **Módulos que no estaban en marcha** o **Módulos desinstalados** | Lo que ya estaba en la memoria se queda. Si hubo algo más en el periodo, falta: añádelo a mano |
| **No se ha podido leer quién era socio** | Esas personas salen en **Sin datos**. Regenera más tarde |
| **Vuelven a salir actividades que habías ocultado** | Han dejado su evento o ahora son de otro tipo. Decide otra vez si salen |
| **Lo que escribiste de** alguna actividad **ya no se usa** | Esas actividades ahora forman parte de otra o ya no están. Repite el cambio donde toque |

En **Mostrar solo**, el filtro de la tabla, eliges **Con aviso** para ver las actividades que tienen alguno. En la fila se lee cuál es.

## Los ajustes

En **Configuración**, abre **Memoria de actividades**:

- **Mes en que empieza el ejercicio**: sirve para proponer el periodo de las memorias nuevas.
- **Tramos de edad de los socios**: en cuántos grupos se cuentan los socios al cierre. Un cambio vale desde la próxima vez que se genere una memoria. Mejor pocos y amplios, para que no delaten la edad de nadie: esas cifras salen también en la edición para entidades externas. Solo hay tramos si la web lleva un registro de socios con su fecha de nacimiento.
- **Introducción por defecto**: se copia en cada memoria nueva. Cambiarla no toca las que ya existen.

## Si algo no sale bien

- **"El periodo se solapa con el de la memoria…"**: esos días ya son de otra. Cambia las fechas, o abre la que ya existe.
- **"No se ha podido generar la memoria"**: se queda como estaba. Vuelve a intentarlo y, si falla otra vez, avisa a la administración de la web.
- **"Sus ajustes no valen"**: abre **Memoria de actividades** en **Configuración**, revisa los ajustes y guárdalos.
- **Falta una actividad**: mira en **No suman** y en **Todas**. Si no está en ninguna, comprueba en la web que esté publicada y que su fecha sea del periodo.
- **No puedes cambiar nada**: la memoria se está generando o está cerrada.

[[action:filament.admin.resources.memorias-de-actividades.index|Ver las memorias]]
[[action:filament.admin.configuracion.pages.memoria-de-actividades|Abrir los ajustes]]
