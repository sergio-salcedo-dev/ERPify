# Glossary — Spanish terms

The Spanish words of the application: `pwa/messages/es/` and `api/translations/*.es.yaml`. New copy uses the term this
list gives; a term it lacks joins it in the same change. Correcting one means changing the catalogues and this file
together. A source names the section that uses the word. **Not approved yet:** the owner approves or corrects this list
([`adr/i18n.md`](../adr/i18n.md), "Open, the owner's"); until then every row without a source is a proposal.

Voice: informal second person (**tú**), "back office" untranslated and in two words in both languages, both as
`messages/es/auth.json` already reads.

## Terms the documentation already uses

| English | Spanish | Source |
| --- | --- | --- |
| Projects | Obras | `docs/bounded-contexts.md`, Projects / Construction ("`Project` (obra)") |
| Clients, Customers | Clientes | `docs/bounded-contexts.md`, the note that opens the commercial contexts |
| Follow-ups | Seguimientos | `docs/bounded-contexts.md`, Commercial |
| Quotes | Ofertas | `docs/bounded-contexts.md`, CommercialProposal ("oferta económica y técnica al cliente") |
| Budget | Presupuesto | `docs/bounded-contexts.md`, CommercialProposal (internal, distinct from the offer) |
| Delivery Notes | Albaranes | `docs/bounded-contexts.md`, External Portals |
| Purchase Orders | Pedidos (de compra) | `docs/bounded-contexts.md`, External Portals; the qualifier is proposed |
| Commissions | Comisiones | `docs/bounded-contexts.md`, Commissions |
| Invoicing | Facturación | `docs/bounded-contexts.md`, Finance |
| Treasury | Tesorería | `docs/bounded-contexts.md`, Finance |
| Transactions | Movimientos bancarios | `docs/adr/bank-bankaccount-modeling.md`, the persistence-strategy guide |
| Bank accounts | Cuentas bancarias | `docs/product-roadmap.md`, Estado de partida |
| Suppliers, Provider | Proveedores, Proveedor | `docs/bounded-contexts.md`, Procurement & Inventory |
| Subcontractor | Subcontrata | `docs/bounded-contexts.md`, Workforce & Time Tracking |
| Purchasing | Compras | `docs/bounded-contexts.md`, Procurement & Inventory |
| Stock Control | Control de stock | `docs/bounded-contexts.md`, Procurement & Inventory |
| Catalog | Catálogo | `docs/bounded-contexts.md`, Procurement & Inventory |
| Pavement Configurator | Configurador de pavimentos | `docs/product-roadmap.md`, UX & transversal |
| Studies | Estudios | `docs/bounded-contexts.md`, Budgeting & Estimation |
| Employees | Empleados | `docs/bounded-contexts.md`, Workforce & Time Tracking |
| Organization | Organización | `docs/bounded-contexts.md`, Organization |
| Tasks | Tareas | `docs/bounded-contexts.md`, Projects / Construction ("tarea") |
| Users | Usuarios | `docs/product-roadmap.md`, Estado de partida |
| Notifications | Notificaciones | `docs/product-roadmap.md`, Buckets de complejidad |
| Settings (of a person) | Ajustes | `docs/product-roadmap.md`, Buckets de complejidad ("perfil/ajustes") |
| Public tender | Licitación pública | `docs/product-roadmap.md`, UX & transversal |
| Certification | Certificación | `docs/product-roadmap.md`, UX & transversal |
| Holder (of an account) | Titular | `docs/adr/bank-bankaccount-modeling.md`, the persistence-strategy guide |
| Identifier | Identificador | `docs/product-roadmap.md`, Estrategia de implementación (Etapa 1) |
| Evidence (of an account) | Documentos justificativos | `docs/product-roadmap.md`, Estado de partida ("cuentas bancarias, con documentos justificativos") |
| Erase, erasure (of a document) | Borrar, borrado | `docs/product-roadmap.md`, Estado de partida ("borrado RGPD"); "Eliminar" is the ordinary delete |

## Proposals, with no source in the documentation

| English | Spanish proposed | What to decide |
| --- | --- | --- |
| Price Lists | Tarifas | `docs/bounded-contexts.md`, Workforce & Time Tracking, uses "tarifa" for a labour rate; "Listas de precios" avoids the clash |
| Sales, Sales & CRM | Ventas, Ventas y CRM | The documentation calls the context "Commercial" |
| Sales Orders | Pedidos de venta | |
| Technical Office | Oficina técnica | |
| Technical Studies | Estudios técnicos | |
| Systems Catalog | Catálogo de sistemas | |
| Products Catalog | Catálogo de productos | |
| Brands & Manufacturers | Marcas y fabricantes | |
| Departments | Departamentos | |
| Finance | Finanzas | |
| Banks | Bancos | The documentation keeps "Banks" |
| Cash Flow | Flujo de caja | The documentation writes "cashflow" |
| Project Costs | Costes de obra | |
| Budget vs Actuals | Presupuesto frente a real | |
| AI Reports | Informes con IA | |
| External Portals | Portales externos | |
| Client Portal, Provider Portal | Portal del cliente, Portal del proveedor | |
| Insights | Análisis | |
| Reports & Analytics | Informes y análisis | Sits under "Análisis" in the menu |
| Audit Logs | Registros de auditoría | |
| System Health, System Status | Estado del sistema, Estado del servicio | Two routes, so two names |
| Configuration (menu section) | Configuración | The section; apart from the two rows below |
| Settings (of the installation) | Configuración general | The installation's page inside that section |
| Profile settings | Ajustes del perfil | A person's own, listed as "Ajustes" in the menu |
| Features & Modules | Funciones y módulos | |
| Technical Explorer | Explorador técnico | |
| Data Dictionary | Diccionario de datos | |
| Dashboard | Panel de control | |
| Roadmap | Hoja de ruta | |
| Coming soon, Soon | Próximamente, Pronto | |
| Recovery secret | Secreto de recuperación | As `messages/es/auth.json` reads. The shell's notice quotes the label of the profile panel, and a test ties the two |
| Bank code | Código | "Nombre corto" names what the API calls it (`shortName`) |
| Currency | Moneda | "Divisa" is a foreign currency |
| Account status: Active, Inactive, Closed | Activa, Inactiva, Cerrada | Feminine, after "cuenta" |
| Bank status: Active, New | Activo, Nuevo | Masculine, after "banco" |
| Alias | Alias | |
| Ownership certificate | Certificado de titularidad | The name banks give the document |
| Received, Scanning, Ready, Quarantined, Scan failed | Recibido, Analizando, Listo, En cuarentena, Análisis fallido | States of a document; the Documents pages reuse them |
| Attach | Adjuntar | A document to an account; filing it in Documents is "archivar" |
| Legal basis, retention reason | Base jurídica, motivo de conservación | Of a document; the API's messages use them and the Documents pages reuse them |
| Idempotency key | Clave de idempotencia | |
| Required, too long (a rule) | "X es obligatorio", "X no puede superar los N caracteres" | The same wording in the PWA's forms and in the API's violations |

### Identity, security and audit

The documentation names these concepts in English or in ADR prose. `docs/adr/audit-activity-log.md`, written in Spanish,
uses "auditoría", "actor" and "recurso", which are taken from there; the rest is proposed.

| English | Spanish proposed | What to decide |
| --- | --- | --- |
| Audit, Audit trail, Audit timeline | Auditoría, Registro de auditoría, Cronología de auditoría | |
| Export (a list to a file) | Exportar, exportación | `docs/product-roadmap.md` says "exportación de auditoría" |
| Actor, Resource, Correlation | Actor, Recurso, Correlación | |
| Anonymous, System, API key (actor types) | Anónimo, Sistema, Clave de API | |
| Erase, erasure (GDPR) | Suprimir, supresión (RGPD) | The RGPD's own word, kept apart from "eliminar", which is any other deletion |
| De-identify | Desvincular de su identidad | Not "anonimizar", which promises more than the system does: the person's audit entries keep one shared pseudonym |
| Two-step verification | Verificación en dos pasos | |
| Second factor | Segundo factor | |
| Authenticator app, Authentication code | Aplicación de autenticación, Código de autenticación | |
| Recovery codes | Códigos de recuperación | Not the recovery secret, which is one credential |
| Setup key, Setup link | Clave de configuración, Enlace de configuración | |
| A borrowed session (cannot…) | Para que nadie pueda… solo con tener tu sesión abierta | The English is an image; the Spanish says who and how |
| Revoke (a secret, an invitation) | Revocar | |
| Sign out of other devices | Cerrar la sesión en los demás dispositivos | |
| Viewer, Editor, Manager, Admin, Audit Reader | Lector, Editor, Gestor, Administrador, Lector de auditoría | Role names |
| Invited, Active, Suspended, Deactivated, Revoked | Invitado, Activo, Suspendido, Desactivado, Revocado | User statuses |
| Reinstate (a suspended member) | Readmitir | Not "reactivar", which reads as undoing a deactivation |
| Member | Miembro | A user, in the sentences of an administrative act |
| Evidence (of a bank account) | Documento justificativo | In the audit action names; the bank-account pages use the same words |

### Public pages, system status and planned modules

From the documentation: "licitación", "partida", "centro de coste", "imputar", "parte de trabajo", "subcontrata", "mano de
obra", "desviación", "cuello de botella", "hito" and "lead" (untranslated) are the words of `docs/bounded-contexts.md`.
The rest is proposed.

| English | Spanish proposed | What to decide |
| --- | --- | --- |
| ERP for Construction | ERP para la construcción | As the site title already reads |
| Operational, Degraded, Disrupted, Checking… | En funcionamiento, Servicio degradado, Servicio interrumpido, Comprobando… | One wording for an API and for a database, whatever its gender |
| All Systems Operational | Todos los sistemas en funcionamiento | |
| Partial Service Disruption, Service Disruption | Interrupción parcial del servicio, Interrupción del servicio | |
| FrontOffice API, BackOffice API | API del front office, API del back office | "Front office" untranslated, like "back office" |
| Privacy Policy, Terms of Service | Política de privacidad, Términos del servicio | The links lead nowhere yet; the legal texts are the owner's |
| Members (of an organization), Joined | Miembros, Incorporación | |
| Document preview | Vista previa del documento | |
| Budgeting & Estimation engine | Motor de presupuestos y estimación | |
| Configurator & Dynamic Pricing | Configurador y precios dinámicos | |
| Workforce & Time Tracking | Personal y control de horas | |
| Cost Allocation Engine | Motor de imputación de costes | |
| Commission Engine | Motor de comisiones | |
| Feature flags | Activación de funciones | |
| Advanced analytics | Análisis avanzado | |

### Roadmap, documentation and about

From the documentation: `docs/bounded-contexts.md` and `docs/product-roadmap.md` give "lenguaje ubicuo", "emite",
"consume", "obra", "licitación", "certificación (a origen)", "medición", "parte de trabajo", "imputación de costes",
"embudo", "subcontrata", "autónomo" and "hoja de ruta"; module and screen names are those of the menu. The names of contexts, terms,
aggregates, events and payloads are identifiers and stay as the model writes them. The rest is proposed.

| English | Spanish proposed | What to decide |
| --- | --- | --- |
| Done, In progress, Planned (a roadmap submodule) | Hecho, En curso, Pendiente | Not "Planificado", which promises a date |
| Critical, High, Medium, Low | Crítica, Alta, Media, Baja | They qualify "prioridad" and "complejidad" |
| Needs it covers | Necesidades que cubre | |
| Bounded context | Contexto delimitado | |
| Strategic north | Norte estratégico | |
| Behind the scenes | Entre bastidores | |
| Queue, worker | Cola, worker | "Worker" untranslated and explained where it first appears |
| Domain event, Integration event | Evento de dominio, Evento de integración | |
| Anti-Corruption Layer | Capa anticorrupción (Anti-Corruption Layer) | |
| Civil engineer, Sales manager, Finance manager, Developer | Ingeniero de caminos, Gestor comercial, Gestor financiero, Desarrollador | Masculine as a role name, like the user roles above |
| Site (the area of the about page) | Obra | |
| tenant, rollout, outbox, keyset, backend | tenant, despliegue, outbox, keyset, backend | Technical words a developer reads on these pages |
| Build (of software) | Compilación | "Construcción" is the sector's own word and would mislead here |
