# Architecture

This branch targets OMP 3.5 and PHP 8.2. The plugin keeps its existing layers:

- Hooks, listeners, handlers and endpoints adapt OMP input and present results.
- Services coordinate registration, synchronization and file workflows.
- Factories transform supplied metadata into Thoth inputs.
- Repositories encapsulate GraphQL operations and interpret remote lookup failures.
- `OmpMetadataSource` loads the OMP data and URLs needed by book, chapter and location factories.

## Dependency construction

`ThothContainer` and its providers construct dependencies separately for each context. Configuration,
client and permission repository use that explicit context ID. Existing facades remain available at
OMP presentation boundaries; application services do not resolve collaborators through them.

Endpoint and listener constructors receive service factories where resolution must be deferred.
Registering routes and publishing a book in OMP can proceed without loading Thoth credentials or
initializing the Thoth client. The provider supplies these closures to the endpoint and listener.

## Registration

Editors use **Register** on the **Publication** tab before or after publishing in OMP. They select
an imprint and, when the submission has multiple publication versions, the version to send. On the
Thoth management page, bulk registration sends one request per selected title with the chosen
imprint and uses each submission's current publication version. Publishing in OMP alone leaves an
unlinked submission unregistered.

`ThothBookRegistrationService::register()` creates the book as `Forthcoming`, registers its metadata,
and persists the submission's `thothWorkId`. The chosen work type is an explicit argument.

The result contains the remote work ID, its status, and warning translation keys. Notifications are outside
this operation. The local cover metadata and the submission link are saved in one database
transaction. After an exception following remote creation, the service restores the publication's
book ID and cover fields. If the work is still unlinked in the press, the service attempts to delete
each chapter created during registration, then the book. It records each chapter ID as soon as
Thoth returns it, before registering chapter metadata or the relation. If any deletion fails,
`ThothRegistrationException` retains the original failure and the deletion errors by work ID.

OMP rolls back its local writes when registration fails. Thoth applies its own deletion rules, so
some remote effects may remain. The service reports incomplete compensation to the caller.

Registration and compensation take a shared lock on the press. Registrations for different
submissions can run in parallel, while the exclusive submission lock serializes repeated attempts
for the same submission. Linking an existing work takes an exclusive press lock before checking
that the work is still available. Contributor lookup and creation or update use a separate,
short-lived lock scoped to the press, since contributors can be shared by different books.

## Synchronizing a linked book

`PublicationEditListener` sends selected changes to the catalogue entry, DOI, title and abstract
when a publication with a Thoth link is edited. **Update Metadata** explicitly reconciles the
linked book and its chapters. The synchronization updates the existing work and preserves its
Thoth status.

Synchronization applies remote updates in sequence. A later failure can leave earlier updates in
place. When setup of a newly created chapter fails, the plugin attempts to delete that chapter and
reports its ID if deletion fails.

## Metadata and results

`ThothBookFactory`, `ThothChapterFactory` and `ThothLocationFactory` receive explicit metadata. They
do not query repositories, resolve URLs or inspect the current HTTP request. `OmpMetadataSource`
is the OMP-specific boundary for that preparation and rejects missing required entities.

The top-level synchronization method, `ThothBookService::update()` and each
`synchronizeByPublication()` return `list<string>` containing warning translation keys. An empty
list means no warnings; failures are exceptions. The coordinator preserves execution order and
removes duplicate warnings. Lower-level reconciliation methods may still return a boolean describing
a specific outcome, such as skipped deletion.

Work lookup distinguishes confirmed absence from API failure. Only the documented missing-record
response is translated to `null`; authorization, transport and other query errors propagate. This
translation lives in the work repositories, including lookups by DOI.

## Validation

Tests cover lookup failures, registration stages and failed compensation, explicit metadata mapping,
context isolation, warning aggregation, listener delegation and route registration through the real
OMP hook dispatcher. Existing reconciliation tests remain in place.

Run the plugin's PHPUnit suite through the OMP 3.5 runner described in the README. JavaScript tests
can be run with `node --test plugins/generic/thoth/tests/js/*.test.mjs` from the OMP root.

The corresponding OMP 3.3 and 3.4 branches require their own adaptations and validation; the PHP 8.2
syntax and OMP integration in this branch must not be copied to them mechanically.
