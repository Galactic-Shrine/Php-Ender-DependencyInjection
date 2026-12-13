# ender/dependency-injection

Standalone lazy dependency injection container.

PHP 8.4+, namespace `GalacticShrine\Ender\DependencyInjection\`, package autonome.

`Autowire()` registers a reflected class as a lazy service. `GetByType()`
uses the service registered under the requested type or a unique compatible
candidate. An explicit alias can select an implementation. Class definitions
and known factory result types participate without instantiating the services.
