# Memoria de actividades

Memoria anual de actividades de la asociación para la plataforma GuildForge. Genera un borrador por ejercicio con lo que registra la web (eventos, partidas, sesiones de campaña y torneos, con sus asistentes socios y no socios), que la junta repasa y completa. De él salen una edición para entidades externas (ayuntamiento, registro de asociaciones, subvenciones) y otra para socios, en una vista imprimible y en una hoja de cálculo con una fila por actividad para copiar en los formularios oficiales.

Para quien la usa hay dos guías en la ayuda del panel: "Preparar la memoria de actividades" y "Cerrar, imprimir y presentar la memoria". Aquí está cómo funciona por dentro y por qué.

## Memorias

En el panel, *Asociación → Memorias de actividades*, quien tiene el permiso "Gestionar las memorias de actividades" crea una memoria por ejercicio:

- **Periodo**: primer y último día, ambos incluidos. Son fechas de calendario, no instantes. Se propone uno (ver "Qué periodo se propone") y se puede cambiar.
- **Ejercicio**: un texto corto que se rellena con los años del periodo ("2026", "2026-2027") mientras nadie escriba otro.
- Dos memorias no pueden compartir ningún día. Se comprueba al guardar con un cerrojo, así que dos altas a la vez tampoco se solapan.
- **Estados**: borrador, generando y cerrada. Solo se edita, se genera y se repasa un borrador, y no se borra una memoria mientras se genera.
- Borrar una memoria, también cerrada, pide confirmación con casilla obligatoria. Se borran de una en una.
- La búsqueda del panel encuentra las memorias por su ejercicio y lleva a su página.

### Qué periodo se propone

El ejercicio empieza en el mes que dicen los ajustes y dura doce meses. "Hoy" es el día en la zona horaria del sitio.

1. **El último que ha terminado**, si ninguna memoria tiene un día suyo y la web tuvo alguna actividad en él.
2. Si no, **el que está en curso**, si está libre.
3. Si el que está en curso no está libre, **el primero entero después de todas las memorias**, aunque todavía no haya empezado. Puede pasar con el terminado libre, si la web no tuvo nada en él.

- Nunca se propone uno que el formulario rechace: basta con que otra memoria tenga un día suyo para pasar al siguiente. No se proponen trozos. Quien cambie el mes de inicio y necesite una memoria más corta escribe los días.
- Si se puede leer que en el terminado no hubo nada, se pasa al que está en curso: en una web nueva, una memoria vacía del año pasado no sirve. Si algún origen no contesta, se propone el terminado igual. Los módulos desactivados no se tienen en cuenta.
- La web solo se pregunta por ese ejercicio, y solo si está libre.
- No se ofrecen ejercicios más antiguos que se quedaran sin memoria.

## Generar el borrador

"Generar" (y "Regenerar", que pide confirmación) está en la página de la memoria. Lanza un trabajo en cola y la página enseña "Generando…" hasta que acaba, sin tener que recargarla.

El trabajo pregunta a cuatro contratos del core, siempre fuera de una transacción, y luego guarda todo en una sola:

| Contrato | Qué da |
|---|---|
| `PeriodActivitiesInterface` | Las actividades que empiezan en el periodo |
| `EventParticipantsInterface` | Los asistentes de cada evento, una lectura por evento |
| `AssociationMemberHistoryInterface` | Quién era socio el día de cada actividad, y el movimiento de socios del periodo |
| `PeriodTotalsInterface` | Cuánto hubo en el periodo de lo que cuenta cada módulo (encuestas, foro, uso del local), solo totales |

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
- **Resumen**: suma solo las actividades de primer nivel, con lo que dice la junta (ver "Repasar el borrador"). Se suma cada vez que se mira, no se guarda, y dice cuándo se generó. Si las dos ediciones no dicen lo mismo, hay un resumen de cada una. Cuando de alguna no se conoce la asistencia, el total es la suma de las conocidas y dice cuántas faltan. Si no se conoce ninguna, no hay total. Las personas distintas juntan asistencia comprobada e inscripciones cuando hay de las dos, y se dice.
- **Personas distintas**: "al menos N", un mínimo seguro. N es el mayor de dos números: las cuentas distintas de todo el periodo, y las personas que hubo seguro en la actividad con más gente. En una partida, una sesión o un torneo nadie está dos veces, así que son todas. Un evento junta varias cosas y puede contar a alguien más de una vez: ahí es el mayor de sus cuentas, sus invitados con correo y la actividad de dentro con más gente, nunca la suma. No se suman cuentas e invitados: el mismo invitado puede venir diez veces, y quien vino como invitado en enero puede tener cuenta en febrero. Para la actividad con más gente valen también las cifras de una lectura anterior que sigan sumando, porque cada fila guarda ese mínimo.
- **Asistencias de personas sin cuenta**: se dicen al lado, una por cada vez que alguien vino sin cuenta. Quien ya no se puede identificar no está ahí, sino en "sin datos".
- **Voluntarios**: quienes organizaron o dirigieron, con la misma regla. Los de un evento son los de lo que contiene y sigue sumando. La web no sabe quién organiza un evento, así que si nadie consta es "No se sabe", nunca 0. Quien dirige una partida de un evento con su cuenta cuenta como asistente del evento y también como voluntario. Quien la dirige sin cuenta es solo voluntario.
- **Jugadores de una campaña**: la misma regla con sus sesiones. De quienes tienen cuenta se dice si eran socios, según la última sesión que jugó cada uno. De quienes no la tienen se dicen las asistencias, aparte las de invitados y las de personas que no se pueden identificar.
- **Socios de la asociación**: al inicio, altas, bajas, al cierre y por edades, en los tramos de los ajustes, con el motivo cuando algo no se sabe.
- **Vida interna**: los totales que da cada módulo, con los nombres que él les pone, ya traducidos. La memoria no conoce ningún módulo: pinta lo que le dan. Un 0 que se ha leído es un 0. Si ningún módulo ofrece totales, no hay apartado.

### Regenerar

- Cada actividad se reconoce por su origen y su id en la web, y conserva su fila de una generación a otra. Regenerar solo escribe los valores de la web en `activity_report_activities`. Lo que dice la junta está en `activity_report_reviews`, y una generación lo lee y nunca lo cambia, así que no se puede pisar. De esa tabla solo toca `seen`, la copia de lo que decía la web, para borrar los textos de lo que ya no está.
- **Solo un origen que contesta cambia lo suyo.** Si uno falla, o su módulo está desactivado, lo que ya había se queda como estaba, sigue sumando y la memoria lo dice. Si falla la lectura de eventos, las partidas siguen dentro de los eventos que ya había.
- Lo que un origen leído ya no da se marca, deja de sumar y pierde el lugar (ver "Lo que ya no está en la web"). Su fila se queda hasta que se cierra la memoria. Si vuelve, se desmarca, con el lugar que diga la web. Mientras su origen no conteste sigue marcado, aunque el periodo cambie. Tampoco suma lo que se aplaza a una fecha por llegar ni lo que queda fuera si se cambia el periodo. El resumen dice cuántas hay que no suman.
- Si no se pueden leer los participantes de un evento que ya tenía cifra, se conserva la anterior entera (total, socios, no socios y sin datos) y se avisa. Como no se guarda quiénes fueron, esas personas no se pueden añadir a las distintas, y el resumen lo dice. Con cada cifra se guardan los módulos que estaban en marcha y podían darla. Si falta uno de ellos y la lectura nueva da menos gente, también se conserva la anterior y se avisa, porque no se puede saber si es por el módulo o porque alguien se retiró. Si da la misma o más, vale la nueva. Uno que siempre ha estado desactivado no cambia nada. Lo mismo con las cifras de socios de la asociación, mientras el periodo sea el mismo.

- **La vida interna sigue otra regla**, porque no son filas que repasar sino cifras del periodo entero:
  - Si un origen falla, o no se puede preguntar a su módulo, se queda lo último que se leyó **para el mismo periodo**, y la página lo avisa con su nombre. Si no había nada, o era de otro periodo, no hay cifras: nunca un 0.
  - Si nadie lo ofrece ya, porque su módulo está desactivado o desinstalado, sus cifras se van al regenerar.
  - Un fallo no impide generar ni cerrar. Lo dicen la página y el diálogo de cerrar.
  - Lo que no se pudo leer se guarda aparte de lo de las actividades (`internal_life`), para que no salga ninguna nota en la edición externa. En la página, un módulo que no responde a ninguno de los dos se nombra una vez. Un origen de actividades y otro de totales que fallan son dos avisos, aunque sean del mismo módulo.
  - Una memoria generada antes de que existiera no la tiene (`null`). Mientras es un borrador, la página lo dice y propone regenerarla, y el diálogo de cerrar avisa. Una cerrada no habla de ella.
- Una partida que pasa a ser sesión de una campaña cambia de origen, y con él de fila. La antigua se marca en cuanto la web da la nueva, aunque falle su origen, así que no sale dos veces.
- Los jugadores de una campaña que no se puede leer se conservan si el periodo y las sesiones son los mismos. Si no, "No se sabe".

### Los tramos de edad

- Se leen de los ajustes al empezar cada generación, y se guardan con las cifras de cuánto a cuánto va cada tramo. Por eso cambiarlos no toca lo ya generado ni lo cerrado, y tampoco obliga a regenerar.
- Si al regenerar no se puede leer el historial de socios, se queda lo que había, con los tramos de entonces, y se avisa.
- Solo los da un registro de socios con fechas de nacimiento. Si los socios salen del rol, no hay tramos.

### Si algo va mal

- Dos personas a la vez generan una sola vez: el estado se cambia con la fila bloqueada.
- Cada generación tiene su propio id. Un trabajo atrasado o repetido no escribe nada si la memoria ya no espera el suyo, si se cerró o si se borró.
- Tras tres intentos fallidos la memoria vuelve a ser un borrador, con lo que tenía y un aviso.
- Con unos ajustes que no valen ni siquiera se empieza: no se pregunta nada a la web, no se vuelve a intentar, y la memoria queda como estaba con un aviso que dice dónde arreglarlos (ver "Ajustes").
- `activity-report:release-abandoned-generations`, cada cinco minutos, hace lo mismo con las que no van a acabar: 30 minutos después de que empezara el último intento, o dos horas después de pedirla si nadie la cogió. Si el programador de tareas no corre, la página lo dice igual pasado ese tiempo y deja volver a generar.
- Al impersonar no se genera, en ninguno de los dos modos: la cola no se ejecuta, y el botón lo dice.

## Repasar el borrador

En la página de la memoria, la tabla de actividades tiene una pestaña por sección y "Todas". El menú de tres puntos de cada fila y "Añadir actividad" solo están mientras la memoria es un borrador. Mientras se genera no se puede cambiar nada, y lo que se tuviera abierto se rechaza diciendo por qué.

### Corregir

- Nombre, lugar, asistentes, voluntarios, quién podía ir, precio para socios y para no socios, cada uno por separado, y una descripción breve. Debajo de cada campo está lo que dice la web. **En blanco es "sin corregir"** y vale lo de la web. Un 0 es una corrección.
- **Corregir solo el total de asistentes deja el reparto en "Sin datos"**, también en el resumen. Si se escribe el reparto hacen falta los tres datos, y tienen que sumar el total.
- Si la web cambia después de corregir, se avisa y la corrección sigue valiendo. Al guardar otra vez se da por visto.
- No se puede corregir a "No se sabe" algo que la web sí sabe.
- **Un evento que es una sola actividad con su torneo** se cuenta como el torneo: del evento solo se usan su nombre, las ediciones en las que sale y los voluntarios, que cuentan como un mínimo para el torneo ("Al menos 9"). La cifra exacta de voluntarios, el lugar, los asistentes, los precios, la descripción y lo demás se corrigen en la fila del torneo, y el formulario del evento lo avisa.
- La descripción no está en la web. Empieza a verse en la fila, entera en "Ver detalles", y cuenta como corrección en el filtro "Corregidas".
- De quienes vinieron sin cuenta y de quienes no se puede identificar solo se dice cuántos hubo si cabe en el reparto que escribe la junta.
- De los textos se quita lo que no se ve (caracteres de control, marcas de dirección, espacios de ancho cero). El nombre y el lugar van en una línea. Los precios admiten dos decimales y no se redondean.

### Ocultar y elegir edición

- Cada actividad sale en la edición para entidades externas, en la de socios o en las dos. Ocultarla la quita de las dos sin perder lo elegido. Las ocultas solo están en "Todas", y la que se había ido de la web se quita así de la vista.
- **Ocultar un evento, o quitarlo de una edición, se lleva lo que tiene dentro.** Si no, sus partidas saldrían sueltas y sumarían.
- **Ocultar algo de dentro de un evento solo deja de nombrarlo.** Las cifras del evento no cambian, porque esa gente estuvo en el evento.
- **Lo elegido para un evento vale aunque el evento deje de estar en la web**, porque se despublique o porque se borre. Lo que tenía dentro sigue oculto o en la edición que se eligió para él, y su fila lo explica. Si se vuelve a mostrar el evento, sale por su cuenta.
- Al borrar un evento, sus partidas y sesiones siguen en la web y ya no dicen de cuál eran. La memoria se acuerda: siguen siendo de ese evento mientras la web no lo dé, también si los eventos no se pueden leer. Si dicen otro, vale ese.
- Si la web da el evento y la partida ya no dice que es de él, lo ha dejado de verdad, y no se puede saber qué quería la junta: sale suelta. Lo mismo con un evento que salía dentro de su torneo oculto y ahora sale aparte, y con una partida oculta que pasa a ser sesión de una campaña, que es otra fila. Todas llevan un aviso, también arriba en la página con sus nombres, que se va al guardar algo de cada una.

### Cifras de un evento y de lo que tiene dentro

- Corregir los asistentes o los voluntarios de un evento cambia la cifra del evento y no la de sus partidas. La que suma es la del evento.
- Corregir los asistentes de una partida de un evento no cambia el total del evento: si también está mal, se corrige el evento. Sí puede bajar el mínimo de personas distintas, si venía de esa partida.
- Los voluntarios de un evento salen de lo que tiene dentro. Si se corrigen los de una partida, los del evento pasan a ser un mínimo ("Al menos N"). Si se corrigen los del evento, vale lo escrito.

### Lo que ya no está en la web

El título y el lugar son textos libres, y en las partidas los escribe cualquiera con cuenta: un lugar puede ser la casa de alguien. Por eso no se quedan para siempre cuando la actividad se borra, se oculta o se cancela en la web:

| Cuándo | Qué se borra | Qué se queda |
|---|---|---|
| Al regenerar, si su origen contesta y ya no la da, o la da como otro tipo de actividad | El lugar que daba la web, y el lugar y el título que daba cuando la junta la corrigió (`seen`) | El título, para que la junta sepa cuál es y decida. El de su campaña y las cifras, por si se mantiene. Lo que escribió la junta |
| Al cerrar la memoria, con la misma regla: solo si la última vez que se generó su origen contestó que ya no la da, o la dio como otro tipo de actividad | La fila entera, con todo lo que se escribió de ella | Nada |
| Al cerrar la memoria, también en lo que sigue en la web | El título y el lugar que daba la web cuando la junta los corrigió (`seen`), que pueden ser unos que ya cambiaron allí | Lo que dice la junta, con su versión y su fecha, y lo último que dijo la web |

- **No se borra nada** de lo que la junta mantiene, de lo que no se ha podido leer, de lo aplazado, de lo que queda fuera del periodo ni de lo añadido a mano. **Un fallo de lectura nunca borra**, ni al regenerar ni al cerrar. Cada fila guarda si la última generación supo que ya no está (`is_told_gone`), y las dos cosas miran eso.
- **Puede quedar en una memoria cerrada** algo que ya no está en la web, con su título y, si no se había borrado antes, con su lugar: lo que ya estaba marcado y la última vez no se pudo leer, y lo que un cambio de periodo dejó fuera, estuviera marcado o no, aunque después se borre en la web, porque de esos días no se pregunta. No suma ni sale en ninguna edición, y su fila lo dice. Se va cuando su origen conteste sobre esos días: reabriendo si hace falta, regenerando con un periodo que los tenga y volviendo a cerrar.
- El título de la campaña se queda porque la junta no puede escribirlo: si mantiene una sesión, la campaña saldría sin su nombre.
- **Al cerrar**, el diálogo dice cuántas se van a borrar, las nombra todas con su fecha y pide marcar una casilla. Si alguna está oculta o fuera de una edición, avisa de que volvería sin ocultar. Si no hay ninguna, no dice nada. Se borran en la misma transacción que cierra, y solo las que decía el diálogo: si alguien cambia algo mientras tanto, no se cierra ni se borra.
- Borrarlas no cambia ninguna cifra ni nada de lo que se imprime o se descarga, porque ya no sumaban. **Lo elegido para un evento que se borra pasa a lo que tenía dentro**: si estaba oculto, o solo salía en una edición, sus partidas siguen igual.
- Al reabrir la memoria no vuelven. Si la web las da otra vez y se regenera, entran como nuevas, sin lo que se hubiera escrito de ellas y sin ocultar. De lo que se corrigió antes de cerrar tampoco se avisa si la web cambió su título o su lugar, porque ya no se sabe qué decía.
- Lo que sale en una memoria cerrada se conserva, con su lugar, aunque después desaparezca de la web: es el documento de la asociación.
- Una memoria de antes de esta regla no se toca sola: lo que tenga se borra al regenerarla y después al cerrarla.

- "Mantener en la memoria" hace que vuelva a sumar con lo último que se supo, y "Dejar de mantener" lo deshace. Vuelve sin el lugar que daba la web, que se borró al regenerar, y la junta puede escribirlo en "Corregir". Si ya se mantenía de antes, porque había vuelto y se ha vuelto a ir, el lugar no se toca. Regenerar respeta lo elegido. Si era de un evento que está en la memoria, vuelve dentro de él.
- **Mantener una partida de un evento que sigue en la memoria no suma nada**: suma la cifra del evento. Si a la web le faltan ahora sus asistentes, hay que corregir el evento.
- Un evento que se mantiene, también si se borró, vuelve con lo que tenía dentro y su gente cuenta una vez. Conserva sus voluntarios. Si lo que tenía dentro ya no los da todos, son un mínimo.
- **"Mantener" no caduca.** Si la actividad vuelve a la web, vale lo que diga la web. Si después se cancela, se sigue manteniendo hasta que se pulse "Dejar de mantener".
- No se ofrece cuando la web da ahora lo mismo como otro tipo de actividad (una partida que es sesión de una campaña, también si esa sesión está por celebrar o queda fuera del periodo), porque contaría dos veces. Si ya se mantenía, deja de contar.
- **Lo escrito no pasa de una fila a otra.** Cuando una partida pasa a sesión, o un torneo pasa a verse dentro de su evento, las cifras no significan lo mismo. La página lo avisa con el nombre de la actividad, y el filtro "Con cambios que ya no se usan" enseña qué se había escrito.

### Actividades a mano

- Los mismos campos, con tipo, inicio y fin. Tienen que empezar dentro del periodo, haber empezado ya y durar un año como mucho. Lo que se deja en blanco es "No se sabe".
- Se guardan en la misma tabla, con el origen `manual`, que ningún módulo puede tener. Regenerar no toca nada de lo escrito en ellas. Solo apunta si el periodo las deja fuera y cuánta gente aportan a las personas distintas (`counted`).
- Siempre salen sueltas: no se pueden meter dentro de un evento ni de una campaña.
- Se editan, se ocultan y se borran. Borrar es para siempre y pide marcar una casilla. Las de la web no se borran, se ocultan.

### Personas distintas mientras no se regenera

No se guarda quiénes fueron, así que las personas y los voluntarios distintos solo se cuentan al generar, una vez por edición y sin lo oculto ni lo que no sale en ella. Cada actividad guarda cuánta gente aportó a ese número (`counted`). Si después se oculta, se corrige o se añade algo:

- Las sumas cambian al momento y la página pide regenerar.
- Mientras tanto se resta entera la gente que aportaron las actividades que han cambiado, porque como mucho falta toda ella, y se toma la actividad con más gente si es mayor. El número puede quedarse corto, pero nunca pasarse. Con los jugadores de una campaña es igual.
- Al borrar una actividad a mano se resta en el mismo momento lo que aportó a cada edición, porque su fila ya no estará para compararla, y queda apuntado que hay que regenerar.
- Una memoria generada antes de que hubiera ediciones no sabe qué aportó cada actividad: pide regenerar aunque nadie haya cambiado nada, y de sus campañas solo se dice el mínimo de la sesión con más gente.
- **Una actividad cuyo total corrige la junta solo aporta su cifra**, no las cuentas que sabía la web, porque no se sabe quiénes son los que vinieron. Si el total es el mismo que el de la web, se toman por las mismas personas.
- En los asistentes que escribe la junta cada persona cuenta una vez, también en un evento. El formulario lo pide.

### Dos personas a la vez

Cada cambio lleva la versión de la actividad que se tenía delante. Si otra persona la ha cambiado, o la memoria se ha vuelto a generar, no se guarda nada y se dice, con lo escrito todavía en pantalla. Para seguir hay que cerrar la actividad y abrirla otra vez. Ocultar, mostrar y mantener no piden confirmación ni pisan lo que haya escrito nadie.

## Textos y firma

"Textos y firma", en la página de la memoria, abre un formulario que se guarda entero:

- **Introducción**, que sale en las dos ediciones. Una memoria nueva empieza con la de los ajustes, si hay alguna.
- **Apartados** con título y texto, hasta 20, cada uno para una edición o para las dos, en el orden que quiera la junta. Se ordenan arrastrando o con botones.
- **Firma**, opcional: solo los cargos que firman, hasta seis, con lugar y fecha si se quiere. **El nombre no se pide ni se guarda**: se escribe a mano en el hueco que lleva cada cargo. Sin ningún cargo no hay firma, y el lugar y la fecha no se guardan.
- Todo es texto sin formato, con párrafos. Lo que parezca HTML sale tal cual, y se quita lo que no se ve, igual que en las actividades.
- Están en `activity_report_texts`, aparte de lo que escribe una generación, que ni los lee ni los toca.
- Si otra persona los ha cambiado mientras tanto, la memoria ha dejado de ser un borrador o alguien la ha borrado, no se guarda nada y se dice, con lo escrito todavía en pantalla. Salir sin guardar pregunta antes.

## Cerrar y reabrir

- **Cerrada no cambia nada**: ni generar, ni el ejercicio o el periodo, ni las actividades, ni los textos. Lo decide el servicio con la fila de la memoria bloqueada, así que tampoco entra lo que estuviera a medias: un formulario abierto o un trabajo atrasado en la cola. Solo se puede reabrir o borrar.
- **Se cierra lo que se tenía delante.** Si alguien cambia algo con el diálogo abierto, no se cierra y se dice.
- **No se puede cerrar**, y el diálogo dice por qué, en cuatro casos. Regenerar los resuelve siempre, también si algún origen no contesta:
  - Está sin generar.
  - El periodo ha cambiado desde la última generación.
  - El periodo ya ha acabado y la última generación es anterior a su final, así que puede faltar lo que se hizo después. El final es la medianoche del último día en la zona horaria del sitio.
  - Hay que regenerarla por algo que cambió la junta. Las personas distintas quedarían congeladas en un mínimo más bajo que el real. También si dejó de mantener una actividad que contó la última vez: su evento todavía la tiene en sus cifras, y al borrarla volverían a salir.
- **El resto solo se avisa** en el diálogo: el periodo no ha terminado (y hasta cuándo llega la memoria), quedaban actividades por celebrar, algo oculto vuelve a salir, algo escrito ya no se usa, no se sabe cuánta gente asistió a algo, o no se pudo leer un origen, un módulo o el historial de socios.
- **Cerrar borra** lo que ya no está en la web y nadie mantiene y los textos de la web que se guardaban junto a cada corrección (ver "Lo que ya no está en la web"). Es lo único que cambia al cerrar.
- **Reabrir** pide marcar una casilla. La memoria vuelve a ser un borrador tal como se cerró, también con el aviso de que su última generación falló, si lo tenía. Cerrada no lo enseña.
- **Una memoria cerrada no pide nada.** Cuenta lo que pasó al generarla (qué no se pudo leer, qué módulos no estaban en marcha), sin decir que se regenere ni que se avise a nadie. Los avisos y el filtro sobre cosas por hacer desaparecen.
- **Una memoria cerrada se lee igual** aunque cambien la web, sus módulos o sus socios: todo lo que enseña está en las tablas de este módulo, también los nombres de los orígenes y de los módulos, que se guardan al generar. Las sumas no se guardan, se hacen al mirar, así que **un cambio en `ReviewedDraft` o en `DistinctPeople` cambiaría también las cerradas**: quien lo haga tiene que decidir qué pasa con ellas. Por lo mismo, los máximos de los textos nunca se bajan. Los días y las horas se enseñan en la zona horaria del sitio: cambiar esa zona cambia lo que muestra también una memoria cerrada. El nombre de la asociación que sale en el papel es el que tiene el sitio al imprimir, no el de cuando se cerró.

## Imprimir

"Imprimir", en la página de la memoria, abre una hoja A4 que el navegador imprime o guarda como PDF. Arriba se elige la edición (para entidades externas o para socios) y si lleva el **anexo** con todas las actividades una a una, que por defecto no va. No se imprime si está sin generar, ni si el periodo ha cambiado desde la última generación, que es la misma regla que impide cerrar (`ClosingBlocker::ofPeriods()`): lo que dice sería de otros días. El botón dice por qué. Si solo cambia el ejercicio, vale el que escribió la junta.

- **Un borrador lleva "Borrador" en todas sus hojas**, también mientras se genera o si hay que regenerarlo. Cerrada sale limpia.
- **Solo llega al navegador lo que sale en esa edición**, con lo que dice la junta: ni lo oculto, ni lo de la otra edición, ni ningún aviso del borrador, tampoco en el HTML. Lo que haya que hacer antes de imprimir se dice en la página de la memoria.
- El papel de la de socios dice que lo es, y también el nombre del archivo. En los de la externa nada dice que haya otra.
- **Socios de la asociación**: la edición para socios lleva, después del resumen, cuántos había al inicio, las altas, las bajas y cuántos había al cierre, con su día y por edades. La externa solo dice cuántos había al cierre, dentro del resumen, y en la de socios esa línea no está para no repetirlo. Lo que no se sabe lleva debajo el motivo, con palabras para quien no usa el panel (`print.movement.unknown`, aparte de los motivos de la página de la memoria). Las cifras se guardan desde el principio al generar, así que también sale en una memoria que ya estuviera cerrada.
- **Vida interna**: solo en la edición para socios, después de las actividades, un grupo de cifras por origen. Si uno no se pudo leer y no había nada de antes, lo dice. Si sus cifras se leyeron antes de que acabara el periodo, dice hasta cuándo cuentan, cada uno lo suyo y aunque la lectura fuera buena, porque si no pasarían por las del año entero. Si no se pudo preguntar a algún módulo, dice que puede faltar alguna cifra, sin nombrarlo. En la externa no hay ni cifras, ni nombres, ni avisos.
- **Partidas sueltas**: juntas, con cuántos sistemas distintos, cuántas cada mes y los cinco sistemas más jugados. **Campañas**: una línea cada una. De los jugadores se dice cuántos eran socios solo si todos tenían cuenta. Las sesiones sin campaña indicada van una a una después.
- La descripción que escribe la junta de una partida suelta o de una sesión de campaña solo sale en el anexo.
- **Firma**: un hueco por cargo para firmar y escribir el nombre a mano.
- **Lo que no se sabe se dice**, nunca es un 0, y la columna "Sin datos" solo está si hay alguien en ella. Al pie van las notas que hagan falta:
  - Asistentes contados por inscripción, marcados con un asterisco.
  - Qué es "Sin datos".
  - Que las personas y los voluntarios distintos son un mínimo.
  - Que las cifras de socios de fechas pasadas son aproximadas.
  - Que puede faltar alguna actividad, cuando no se pudo leer algún origen, el core ya no lo ofrece o un módulo no respondía. No dice cuál. Un módulo apagado a propósito que nunca dio actividades no cuenta.
- Si se generó antes de que acabara el periodo, dice hasta qué momento llega, también cerrada.
- Que una cifra sea de una lectura anterior no se dice en el papel. Lo avisa el diálogo de cerrar. La excepción son las de la vida interna, que dicen hasta cuándo cuentan si se leyeron antes de que acabara el periodo.
- Se puede abrir al impersonar en "solo mirar". Lo dice en pantalla, sin nombres, y no sale en el papel.

## Hoja de cálculo

"Hoja de cálculo", en la página de la memoria, descarga un `.xlsx` de la edición que se elija, con una fila por actividad de la primera a la última (las partidas sueltas, una a una). Sirve para copiar los datos en los formularios oficiales. Usa lo que dice la junta cuando lo ha corregido, y sigue las mismas reglas que imprimir: cuándo se puede, qué sale en cada edición y cómo se llama el archivo. Un borrador lo dice también en el nombre de la hoja.

- **17 columnas**: fecha (`AAAA-MM-DD`), hora de inicio, hora de fin, tipo, título, evento al que pertenece, campaña, lugar, acceso, precio para socios, precio para no socios, asistentes, socios, no socios, sin datos, voluntarios y cómo se contó. Los días y las horas son los que ve la gente. Si acaba otro día, la hora de fin lleva también su fecha. La campaña va en blanco en lo que no es de ninguna y en las sesiones que no la indican.
- **Las cifras y los precios son números**, los precios en euros. Lo gratuito es un 0 y lo que no se sabe va en blanco, nunca un 0.
- **Lo que forma parte de un evento no va**, porque en la memoria no se suma aparte, tampoco cuando del evento no se sabe la asistencia. Así la suma de asistentes, socios, no socios y sin datos da lo mismo que el resumen de esa edición. Los voluntarios no, porque el resumen cuenta personas distintas. Una casilla lo incluye y avisa de que la suma puede no dar entonces lo mismo que el resumen.
- **"Cómo se contó"** dice de cada fila si son inscripciones, si lo indicó la junta, si no se sabe la asistencia o cuántos voluntarios hubo, si el reparto de socios es aproximado, si los voluntarios son un mínimo (en su columna va el número) y si forma parte de un evento y no se suma aparte.
- Lo que alguien escribió es siempre texto, también si empieza por `=`, `+`, `-` o `@`.
- En las propiedades del archivo va el título, que es el nombre del archivo con el ejercicio tal como se escribió ("2025/2026" y no "2025-2026"). El autor va en blanco, sin nombres de personas.
- No lleva las altas ni las bajas de socios ni la vida interna, en ninguna edición: es una fila por actividad.
- No lleva las notas del papel sobre la memoria entera: ni hasta cuándo llega si se generó antes de tiempo, ni que pueda faltar alguna actividad. Lo dice la página de la memoria.
- La descarga es una dirección propia (`/hoja-de-calculo`), que comprueba el permiso cada vez y funciona al impersonar en "solo mirar" porque solo lee.

## Ajustes

En *Sistema → Configuración → Memoria de actividades*, con el mismo permiso que las memorias, comprobado también al guardar:

| Ajuste | Por defecto | Cuándo vale |
|---|---|---|
| Mes en que empieza el ejercicio | Enero | Al proponer el periodo de una memoria nueva |
| Tramos de edad de los socios | Hasta 13, de 14 a 30 y 31 o más | Desde la siguiente generación |
| Introducción por defecto | Ninguna | Se copia al crear una memoria, y desde entonces es suya |

- **Tramos**: se escribe la edad en que empieza cada uno, menos el primero, que es siempre 0. Se ordenan solos, no se pueden repetir y van de 1 a 100. Son cinco como mucho, aunque el core admite más, para que no delaten la edad de nadie: esas cifras salen también en la edición para entidades externas. No se obliga a un ancho mínimo. Debajo se lee cómo quedan.
- **Introducción**: los mismos límites y la misma limpieza que la de una memoria, porque pasa por `BoardTexts`.
- Se guardan en la fila del módulo en los ajustes del core (`module_settings:activity-report`), que se borra al desinstalarlo con sus datos.
- Si otra persona los ha cambiado con la página abierta, no se guarda nada y se dice.
- **Se leen de la tabla cada vez** (`ReportSettingsServiceInterface::current()`), nunca de la caché ni de `config()`. Un trabajo en cola usa lo que haya guardado cuando se ejecuta, no lo que había al arrancar.
- **Unos ajustes que no valen no se cambian por los de fábrica**, porque la memoria saldría con otros tramos sin que nadie lo notara. Mientras no se arreglen no se crea ni se genera ninguna memoria, y se dice por qué: al abrir el formulario de crear, al guardarlo y al generar. La página de ajustes se abre igual, avisa, enseña lo que se ha podido leer y se arregla al guardar. Si lo que falla es la base de datos, la generación se vuelve a intentar como con cualquier otro fallo.
- Un ajuste que falta, porque lo añade una versión nueva, sí toma su valor de fábrica.

## Límites conocidos

- Las personas distintas suelen ser más que el mínimo que se dice, sobre todo si vienen muchos invitados.
- El total de un evento puede contar a alguien más de una vez: al invitado de varias mesas, o a quien se apuntó como invitado en una y con su cuenta en otra. El contrato de participantes solo los reconoce por el correo, que no siempre se da y que se borra pasado un tiempo. Por eso el total de un evento antiguo puede subir al regenerar. Cuando hay personas sin identificar, el evento lo avisa. Las personas distintas no tienen ese problema.
- Si se desactiva un módulo que dio gente de un evento y a la vez se apunta otra tanta, la cifra nueva vale y no se nota que falta nadie.
- Una cuenta desactivada es socia o no socia en una partida, y "sin datos" en un evento: cada contrato la da de una manera.
- Si el historial de socios falla un momento, el reparto entre socios y no socios pasa a "sin datos" hasta que se vuelve a generar, aunque antes estuviera bien. El total no cambia.
- Cuando un origen no se ha podido leer, sus personas no se pueden comparar con las demás, porque no se guarda quiénes eran. Las personas distintas pueden bajar hasta que se lea otra vez, y la memoria lo dice.
- Quién era socio se pregunta una vez por cada día con actividades (y por cada 500 cuentas de ese día), que es como lo ofrece el contrato.
- La marca "Borrador", el número de página y la repetición de las cabeceras se han comprobado con Chrome. Otros navegadores pueden no numerar las páginas.
- Al ocultar una actividad con el teclado, su fila desaparece y el foco vuelve al principio de la página.
- Los módulos inactivos o desinstalados se nombran, pero no se sabe si tenían actividades.
- La hora se escribe como la marca el reloj. La noche en que se atrasa la hora, el final de una actividad puede parecer anterior a su inicio ("02:30" y "02:10"), en el papel y en la hoja de cálculo.

## Datos personales

El módulo no guarda datos personales, y lo declara con `keepsNoPersonalData()`. Los ids de las cuentas solo existen en memoria mientras se genera: se guardan cifras, nunca ids ni nombres ni nada sacado de ellos, tampoco en la cola, en los trabajos fallidos, en la caché ni en los registros. No se guarda quién creó, generó, repasó ni cerró una memoria. De quien firma solo se guarda el cargo.

Lo que sí hay es texto libre, que podría nombrar a alguien y no se puede comprobar:

- **De la web**, el título y el lugar de cada actividad y el título de su campaña, que son los que enseña su página. No se guardan de quién son ni sirven para buscar a nadie. Cuando la actividad desaparece de la web, el lugar se borra al regenerar y el resto al cerrar la memoria, salvo que la junta la mantenga. Hay dos casos en que se queda hasta que se pueda comprobar: si su origen no se pudo leer la última vez, y si un cambio de periodo la dejó fuera. Lo que decía la web cuando la junta corrigió algo se borra al cerrar. Lo que sale en una memoria cerrada se conserva, porque es el documento de la asociación.
- **De la junta**, los nombres, los lugares, las descripciones, la introducción, los apartados y la introducción por defecto de los ajustes. Los formularios piden no nombrar a personas.

Los socios por edades son solo cuántos hay en cada tramo, cinco como mucho. La fecha de nacimiento no sale nunca del registro de socios.

## Permisos

| Permiso | Para qué |
|---|---|
| `activity-report.manage` | Ver, crear, editar, generar, repasar, cerrar, reabrir, imprimir, descargar y borrar las memorias, cambiar los ajustes y leer las guías. Sin él no aparece ni la entrada del menú |

Ningún rol lo tiene por defecto: la administración lo concede en el editor de roles.

## Requisitos

- GuildForge core `^3.132`
- PHP >= 8.5, Laravel >= 13, Filament 5
- La cola y el programador de tareas en marcha

El core rechaza el módulo si no se cumplen (`module.json` → `requires`). No depende de otros módulos ni añade páginas públicas.

## Desarrollo

Con el módulo en `src/modules/activity-report` del core, desde `src/`:

```bash
vendor/bin/phpunit -c modules/activity-report/phpunit.xml
sh scripts/check-module-quality.sh all activity-report
php artisan knowledge:lint --module=activity-report
```

`ReportGuidesTest` comprueba que las guías nombran los botones y los avisos como están en `lang/es`: si cambia uno, hay que cambiar la guía.

El cálculo está en `src/Domain/Draft` y no toca la base de datos. Qué actividades cuentan lo decide solo `CountingActivities`, al generar y al repasar: si no coincidieran, una memoria recién generada pediría regenerar para siempre (`GeneratedAgainTest`). Las personas distintas se calculan solo en `DistinctPeople`. Las sumas, solo en `ReviewedDraft` (`src/Domain/Review`), que junta lo de la web con lo de la junta: `ActivityReviewServiceInterface::report()` lo da ya montado, por edición, para el panel y para lo que se imprima o descargue. Qué dice cada edición lo decide solo `EditionContents` (`src/Domain/Editions`), sin base de datos: lo que se imprima o descargue se pinta con lo que da, así que lo que no es de la edición no está a mano. También decide qué actividades se listan (`activities()`), y las notas al pie salen de esa misma lista. Lo que solo es para socios va en una parte propia, que en la externa es `null`: el movimiento de socios está en `movement` (`MemberMovement`), y `MembersAtClosing`, que es de las dos, no lo tiene. La vida interna está en `internalLife` (`PublishedInternalLife`). `EditionContentsServiceInterface::of()` lo lee todo con la fila de la memoria bloqueada para escribir, para no mezclar dos versiones. `AlwaysAtLeastTest` compara el mínimo, las actividades y las asistencias con lo que hubo de verdad en cientos de ejercicios al azar. `DraftComposer` recibe lo que contesta la web y lo que ya había, y devuelve cifras. `OverlapRaceTest`, `GenerationRaceTest`, `ReviewRaceTest` y `SettingsRaceTest` usan dos conexiones reales y solo corren en PostgreSQL.
