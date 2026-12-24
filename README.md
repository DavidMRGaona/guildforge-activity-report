# Memoria de actividades

Memoria anual de actividades de la asociación para la plataforma GuildForge. Genera un borrador por ejercicio con lo que registra la web (eventos, partidas, sesiones de campaña y torneos, con sus asistentes socios y no socios), que la junta repasa y completa. De él salen una edición para entidades externas (ayuntamiento, registro de asociaciones, subvenciones) y otra para socios, en una vista imprimible y en una hoja de cálculo con una fila por actividad para copiar en los formularios oficiales.

En desarrollo: el trabajo se sigue en las issues de este repositorio. Por ahora se crean, editan y borran memorias y se genera su borrador, que se ve pero no se corrige. Repasarlo, imprimirlo y descargarlo llegan en las siguientes.

## Memorias

En el panel, *Asociación → Memorias de actividades*, quien tiene el permiso "Gestionar las memorias de actividades" crea una memoria por ejercicio:

- **Periodo**: primer y último día, ambos incluidos. Por defecto, el año natural en curso en la zona horaria del sitio. Se puede cambiar para asociaciones con otro ejercicio. Son fechas de calendario, no instantes.
- **Ejercicio**: un texto corto que se rellena con los años del periodo ("2026", "2026-2027") mientras nadie escriba otro.
- Dos memorias no pueden compartir ningún día. Se comprueba al guardar con un cerrojo, así que dos altas a la vez tampoco se solapan.
- **Estados**: borrador, generando y cerrada. Solo se edita y se genera un borrador, y no se borra una memoria mientras se genera.
- Borrar una memoria, también cerrada, pide confirmación con casilla obligatoria. Se borran de una en una.
- La búsqueda del panel encuentra las memorias por su ejercicio y lleva a su página.

## Generar el borrador

"Generar" (y "Regenerar", que pide confirmación) está en la página de la memoria. Lanza un trabajo en cola y la página enseña "Generando…" hasta que acaba, sin tener que recargarla.

El trabajo pregunta a tres contratos del core, siempre fuera de una transacción, y luego guarda todo en una sola:

| Contrato | Qué da |
|---|---|
| `PeriodActivitiesInterface` | Las actividades que empiezan en el periodo |
| `EventParticipantsInterface` | Los asistentes de cada evento, una lectura por evento |
| `AssociationMemberHistoryInterface` | Quién era socio el día de cada actividad, y el movimiento de socios del periodo |

### Qué entra

- Lo que ya ha empezado en el momento de generar. Lo que queda del periodo solo se cuenta, para avisar.
- Las partidas, sesiones y torneos de un evento que está en la memoria van **dentro del evento** y no suman asistencias aparte: el contrato de participantes ya cuenta a esas personas.
- **Un torneo y su evento** son una sola actividad. Si el evento no tiene nada más, sale como torneo, con los asistentes del torneo y el lugar y el precio del evento. Si tiene además partidas, sesiones u otro torneo, sale como evento.
- Si el evento no está en la memoria (es un borrador, es de otro periodo o nunca se ha podido leer), lo suyo sale suelto.
- Cada sesión de campaña es una actividad. La campaña las agrupa.

### Cómo se cuenta

- **Asistentes**: socios, no socios y "sin datos", el día en que empieza cada actividad en la zona horaria del sitio. Los invitados sin cuenta son no socios. Quien ya no se puede identificar, y aquellos de quienes no se sabe si eran socios, son "sin datos", nunca no socios.
- **Una cifra que no se conoce es `null` y se escribe "No se sabe"**, nunca 0. Pasa con un evento cuyos participantes no se pueden leer y con uno en el que nadie se apuntó por la web, porque puede que no usara inscripciones. Si además hay módulos que no están en marcha, no se dice que nadie se apuntó, sino que no consta nadie.
- Los asistentes de un evento son inscripciones confirmadas y jugadores de sus mesas, no asistencia comprobada, y se dice en cada uno.
- **Resumen**: suma solo las actividades de primer nivel. Cuando de alguna no se conoce la asistencia, el total es la suma de las conocidas y dice cuántas faltan. Si no se conoce ninguna, no hay total. Las personas distintas juntan asistencia comprobada e inscripciones cuando hay de las dos, y se dice.
- **Personas distintas**: "al menos N", un mínimo seguro. N es el mayor de dos números: las cuentas distintas de todo el periodo, y las personas que hubo seguro en la actividad con más gente. En una partida, una sesión o un torneo nadie está dos veces, así que son todas. Un evento junta varias cosas y puede contar a alguien más de una vez: ahí es el mayor de sus cuentas, sus invitados con correo y la actividad de dentro con más gente, nunca la suma. No se suman cuentas e invitados: el mismo invitado puede venir diez veces, y quien vino como invitado en enero puede tener cuenta en febrero. Para la actividad con más gente valen también las cifras de una lectura anterior que sigan sumando, porque cada fila guarda ese mínimo.
- **Asistencias de personas sin cuenta**: se dicen al lado, una por cada vez que alguien vino sin cuenta. Quien ya no se puede identificar no está ahí, sino en "sin datos".
- **Voluntarios**: quienes organizaron o dirigieron, con la misma regla. Los de un evento son los de lo que contiene y sigue sumando. La web no sabe quién organiza un evento, así que si nadie consta es "No se sabe", nunca 0. Quien dirige una partida de un evento con su cuenta cuenta como asistente del evento y también como voluntario. Quien la dirige sin cuenta es solo voluntario.
- **Jugadores de una campaña**: la misma regla con sus sesiones. De quienes tienen cuenta se dice si eran socios, según la última sesión que jugó cada uno. De quienes no la tienen se dicen las asistencias, aparte las de invitados y las de personas que no se pueden identificar.
- **Socios de la asociación**: al inicio, altas, bajas, al cierre y por edades (de 14 a 30 años y resto), con el motivo cuando algo no se sabe.

### Regenerar

- Cada actividad se reconoce por su origen y su id en la web, y conserva su fila de una generación a otra. Regenerar solo escribe los valores de la web en `activity_report_activities`. Lo que corrija la junta irá en otro sitio, así que no se puede pisar.
- **Solo un origen que contesta cambia lo suyo.** Si uno falla, o su módulo está desactivado, lo que ya había se queda como estaba, sigue sumando y la memoria lo dice. Si falla la lectura de eventos, las partidas siguen dentro de los eventos que ya había.
- Lo que un origen leído ya no da se marca y deja de sumar, sin borrarse. Si vuelve, se desmarca. Mientras su origen no conteste sigue marcado, aunque el periodo cambie. Tampoco suma lo que se aplaza a una fecha por llegar ni lo que queda fuera si se cambia el periodo. El resumen dice cuántas hay que no suman.
- Si no se pueden leer los participantes de un evento que ya tenía cifra, se conserva la anterior entera (total, socios, no socios y sin datos) y se avisa. Como no se guarda quiénes fueron, esas personas no se pueden añadir a las distintas, y el resumen lo dice. Con cada cifra se guardan los módulos que estaban en marcha y podían darla. Si falta uno de ellos y la lectura nueva da menos gente, también se conserva la anterior y se avisa, porque no se puede saber si es por el módulo o porque alguien se retiró. Si da la misma o más, vale la nueva. Uno que siempre ha estado desactivado no cambia nada. Lo mismo con las cifras de socios de la asociación, mientras el periodo sea el mismo.

- Una partida que pasa a ser sesión de una campaña cambia de origen, y con él de fila. La antigua se marca en cuanto la web da la nueva, aunque falle su origen, así que no sale dos veces.
- Los jugadores de una campaña que no se puede leer se conservan si el periodo y las sesiones son los mismos. Si no, "No se sabe".

### Si algo va mal

- Dos personas a la vez generan una sola vez: el estado se cambia con la fila bloqueada.
- Cada generación tiene su propio id. Un trabajo atrasado o repetido no escribe nada si la memoria ya no espera el suyo, si se cerró o si se borró.
- Tras tres intentos fallidos la memoria vuelve a ser un borrador, con lo que tenía y un aviso.
- `activity-report:release-abandoned-generations`, cada cinco minutos, hace lo mismo con las que no van a acabar: 30 minutos después de que empezara el último intento, o dos horas después de pedirla si nadie la cogió. Si el programador de tareas no corre, la página lo dice igual pasado ese tiempo y deja volver a generar.
- Al impersonar no se genera, en ninguno de los dos modos: la cola no se ejecuta, y el botón lo dice.

### Límites conocidos

- Las personas distintas suelen ser más que el mínimo que se dice, sobre todo si vienen muchos invitados.
- El total de un evento puede contar a alguien más de una vez: al invitado de varias mesas, o a quien se apuntó como invitado en una y con su cuenta en otra. El contrato de participantes solo los reconoce por el correo, que no siempre se da y que se borra pasado un tiempo. Por eso el total de un evento antiguo puede subir al regenerar. Cuando hay personas sin identificar, el evento lo avisa. Las personas distintas no tienen ese problema.
- Si se desactiva un módulo que dio gente de un evento y a la vez se apunta otra tanta, la cifra nueva vale y no se nota que falta nadie.
- Una cuenta desactivada es socia o no socia en una partida, y "sin datos" en un evento: cada contrato la da de una manera.
- Si el historial de socios falla un momento, el reparto entre socios y no socios pasa a "sin datos" hasta que se vuelve a generar, aunque antes estuviera bien. El total no cambia.
- Lo que corrija la junta irá con cada fila y no pasará a otra: ni cuando una partida se convierte en sesión de campaña, ni cuando un evento de un solo torneo gana una partida y la actividad pasa a ser el evento.
- Cuando un origen no se ha podido leer, sus personas no se pueden comparar con las demás, porque no se guarda quiénes eran. Las personas distintas pueden bajar hasta que se lea otra vez, y la memoria lo dice.
- Quién era socio se pregunta una vez por cada día con actividades (y por cada 500 cuentas de ese día), que es como lo ofrece el contrato.
- Los módulos inactivos o desinstalados se nombran, pero no se sabe si tenían actividades.

## Datos personales

El módulo no guarda datos personales, y lo declara con `keepsNoPersonalData()`. Los ids de las cuentas solo existen en memoria mientras se genera: se guardan cifras, nunca ids ni nombres ni nada sacado de ellos, tampoco en la cola, en los trabajos fallidos, en la caché ni en los registros. No se guarda quién creó o generó una memoria.

## Permisos

| Permiso | Para qué |
|---|---|
| `activity-report.manage` | Ver, crear, editar, generar y borrar las memorias. Sin él no aparece ni la entrada del menú |

Ningún rol lo tiene por defecto: la administración lo concede en el editor de roles.

## Requisitos

- GuildForge core `^3.122`
- PHP >= 8.5, Laravel >= 13, Filament 5
- La cola y el programador de tareas en marcha

El core rechaza el módulo si no se cumplen (`module.json` → `requires`). No depende de otros módulos ni añade páginas públicas.

## Desarrollo

Con el módulo en `src/modules/activity-report` del core, desde `src/`:

```bash
vendor/bin/phpunit -c modules/activity-report/phpunit.xml
sh scripts/check-module-quality.sh all activity-report
```

El cálculo está en `src/Domain/Draft` y no toca la base de datos. Las personas distintas se calculan solo en `DistinctPeople`. `DraftComposer` recibe lo que contesta la web y lo que ya había, y devuelve cifras. `OverlapRaceTest` y `GenerationRaceTest` usan dos conexiones reales y solo corren en PostgreSQL.
