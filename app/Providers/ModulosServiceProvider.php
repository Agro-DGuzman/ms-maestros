<?php

declare(strict_types=1);

namespace App\Providers;

use App\Eventos\EventosDeIdentidad;
use App\Push\EnviadorFirebase;
use App\Push\EnviadorPushPorLog;
use Identidad\Application\Auth\IniciarSesion\IniciarSesionHandler;
use Identidad\Application\Auth\SolicitarDesafio\SolicitarDesafioHandler;
use Identidad\Application\Contracts\BovedaDeContrasenas;
use Identidad\Application\Contracts\ColaDePush;
use Identidad\Application\Contracts\DespachadorDeDesafio;
use Identidad\Application\Contracts\DirectorioDeContactos;
use Identidad\Application\Contracts\DirectorioDeIdentidades;
use Identidad\Application\Contracts\EmisorDeToken;
use Identidad\Application\Contracts\EnviadorDeDesafio;
use Identidad\Application\Contracts\EnviadorDePush;
use Identidad\Application\Contracts\RelojDelSistema;
use Identidad\Application\Contracts\VerificadorDeToken;
use Identidad\Domain\Desafios\DesafioRepository;
use Identidad\Domain\Push\PreferenciasDePushRepository;
use Identidad\Domain\Sesiones\SesionRepository;
use Identidad\Infrastructure\Habilitacion\ConciliarIdentidadesCommand;
use Identidad\Infrastructure\Habilitacion\DeshabilitarPersonaCommand;
use Identidad\Infrastructure\Habilitacion\HabilitarPersonaCommand;
use Identidad\Infrastructure\Keycloak\KeycloakAdmin;
use Identidad\Infrastructure\Keycloak\KeycloakEmisorDeToken;
use Identidad\Infrastructure\Keycloak\VerificadorJwks;
use Identidad\Infrastructure\Maestros\DirectorioDeContactosEnProceso;
use Identidad\Infrastructure\Persistence\BovedaCifrada;
use Identidad\Infrastructure\Persistence\EloquentDesafioRepository;
use Identidad\Infrastructure\Persistence\EloquentPreferenciasDePushRepository;
use Identidad\Infrastructure\Persistence\EloquentSesionRepository;
use Identidad\Infrastructure\Push\ColaDePushEnLaravel;
use Identidad\Infrastructure\RelojReal;
use Identidad\Infrastructure\Whatsapp\DespachadorEnCola;
use Identidad\Infrastructure\Whatsapp\EnviadorCloudApi;
use Identidad\Infrastructure\Whatsapp\EnviadorPorLog;
use Identidad\Presentation\Http\EcoDeCodigoDePrueba;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use Maestros\Application\Alcance\ResolutorDeAlcance;
use Maestros\Application\Configuracion\ConfiguracionDeLaApp;
use Maestros\Application\Contactos\BuscadorDeContactos;
use Maestros\Application\Eventos\BuzonDeEntrada;
use Maestros\Application\Eventos\PublicadorDeEventos;
use Maestros\Application\Eventos\SalidaDeEventos;
use Maestros\Application\Eventos\SaludDeLaBase;
use Maestros\Application\Eventos\SellosDePublicacion;
use Maestros\Application\Ingesta\ProcesarEvento\OtrosEventos;
use Maestros\Application\Ingesta\RegistroDeEventos;
use Maestros\Application\Ingesta\ReplicaDeProductos;
use Maestros\Application\Ingesta\ReplicaDePropiedades;
use Maestros\Application\Productos\CatalogoAdministrable;
use Maestros\Application\Productos\CatalogoDeProductos;
use Maestros\Application\Propiedades\PropiedadesDeSocios;
use Maestros\Domain\Contactos\Celular;
use Maestros\Domain\Contactos\ContactoRepository;
use Maestros\Domain\Grupos\GrupoRepository;
use Maestros\Domain\Socios\SocioRepository;
use Maestros\Infrastructure\Alcance\ResolutorPorNumero;
use Maestros\Infrastructure\Catalogo\ProductosSinSapCommand;
use Maestros\Infrastructure\Configuracion\ConfiguracionDesdeLaBase;
use Maestros\Infrastructure\Eventos\ConsumirCommand;
use Maestros\Infrastructure\Eventos\EloquentRegistroDeEventos;
use Maestros\Infrastructure\Eventos\EloquentSalidaDeEventos;
use Maestros\Infrastructure\Eventos\PublicarSociosCommand;
use Maestros\Infrastructure\Eventos\SaludDeLaBaseEloquent;
use Maestros\Infrastructure\Importacion\ImportarMaestrosCommand;
use Maestros\Infrastructure\Persistence\EloquentBuscadorDeContactos;
use Maestros\Infrastructure\Persistence\EloquentCatalogoAdministrable;
use Maestros\Infrastructure\Persistence\EloquentCatalogoDeProductos;
use Maestros\Infrastructure\Persistence\EloquentContactoRepository;
use Maestros\Infrastructure\Persistence\EloquentGrupoRepository;
use Maestros\Infrastructure\Persistence\EloquentPropiedadesDeSocios;
use Maestros\Infrastructure\Persistence\EloquentReplicaDeProductos;
use Maestros\Infrastructure\Persistence\EloquentReplicaDePropiedades;
use Maestros\Infrastructure\Persistence\EloquentSellosDePublicacion;
use Maestros\Infrastructure\Persistence\EloquentSocioRepository;
use Maestros\Infrastructure\Persistence\PropiedadesSinEventoCommand;
use Maestros\Infrastructure\ServiceBus\BuzonServiceBusRest;
use Maestros\Infrastructure\ServiceBus\PublicadorServiceBusRest;
use Psr\Log\LoggerInterface;

final class ModulosServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SocioRepository::class, EloquentSocioRepository::class);
        $this->app->bind(ResolutorDeAlcance::class, ResolutorPorNumero::class);
        $this->app->bind(BuscadorDeContactos::class, EloquentBuscadorDeContactos::class);
        $this->app->bind(ContactoRepository::class, EloquentContactoRepository::class);
        $this->app->bind(GrupoRepository::class, EloquentGrupoRepository::class);
        $this->app->bind(CatalogoDeProductos::class, EloquentCatalogoDeProductos::class);
        $this->app->bind(CatalogoAdministrable::class, EloquentCatalogoAdministrable::class);
        $this->app->bind(ReplicaDeProductos::class, EloquentReplicaDeProductos::class);
        $this->app->bind(PropiedadesDeSocios::class, EloquentPropiedadesDeSocios::class);
        $this->app->bind(SalidaDeEventos::class, EloquentSalidaDeEventos::class);
        $this->app->bind(SellosDePublicacion::class, EloquentSellosDePublicacion::class);
        $this->app->bind(RegistroDeEventos::class, EloquentRegistroDeEventos::class);
        $this->app->bind(ReplicaDePropiedades::class, EloquentReplicaDePropiedades::class);
        $this->app->bind(OtrosEventos::class, EventosDeIdentidad::class);
        $this->app->bind(PreferenciasDePushRepository::class, EloquentPreferenciasDePushRepository::class);
        $this->app->bind(ColaDePush::class, ColaDePushEnLaravel::class);
        $this->app->bind(SaludDeLaBase::class, SaludDeLaBaseEloquent::class);

        // Se arman al usarse: eventos:consumir comprueba antes que la
        // configuración esté completa, y la app HTTP no los necesita.
        $this->app->bind(BuzonDeEntrada::class, fn ($app): BuzonDeEntrada => new BuzonServiceBusRest(
            $app->make(Http::class),
            Config::string('servicebus.namespace'),
            Config::string('servicebus.topic'),
            Config::string('servicebus.suscripcion'),
            Config::string('servicebus.escucha.nombre'),
            Config::string('servicebus.escucha.clave'),
            Config::integer('servicebus.espera_segundos'),
        ));
        $this->app->bind(PublicadorDeEventos::class, fn ($app): PublicadorDeEventos => new PublicadorServiceBusRest(
            $app->make(Http::class),
            Config::string('servicebus.namespace'),
            Config::string('servicebus.publicacion.topic'),
            Config::string('servicebus.publicacion.nombre'),
            Config::string('servicebus.publicacion.clave'),
        ));

        // Se lee de la base en cada pedido: un valor mal cargado rompe solo su
        // endpoint, no la API entera, y un cambio rige sin reiniciar nada.
        $this->app->bind(ConfiguracionDeLaApp::class, fn ($app): ConfiguracionDeLaApp => new ConfiguracionDesdeLaBase(
            $app->make(LoggerInterface::class),
        ));

        $this->app->bind(RelojDelSistema::class, RelojReal::class);
        $this->app->bind(EnviadorDeDesafio::class, function ($app): EnviadorDeDesafio {
            $log = $app->make(LoggerInterface::class);

            if (Config::string('whatsapp.driver') !== 'cloud_api') {
                return new EnviadorPorLog($log);
            }

            return new EnviadorCloudApi(
                $app->make(Http::class),
                Config::string('whatsapp.base_url'),
                Config::string('whatsapp.phone_number_id'),
                Config::string('whatsapp.token'),
                Config::string('whatsapp.plantilla'),
                Config::string('whatsapp.idioma'),
                $log,
            );
        });
        // Como WhatsApp: cualquier valor que no sea `firebase` escribe al log (NP15).
        $this->app->bind(EnviadorDePush::class, function ($app): EnviadorDePush {
            $log = $app->make(LoggerInterface::class);

            if (Config::string('push.driver') !== 'firebase') {
                return new EnviadorPushPorLog($log);
            }

            return new EnviadorFirebase(
                $app->make(Http::class),
                $app->make(Cache::class),
                Config::string('push.firebase.proyecto'),
                Config::string('push.firebase.cuenta_de_servicio'),
                $log,
            );
        });
        $this->app->bind(DirectorioDeContactos::class, DirectorioDeContactosEnProceso::class);
        $this->app->bind(DespachadorDeDesafio::class, DespachadorEnCola::class);
        $this->app->bind(DesafioRepository::class, EloquentDesafioRepository::class);
        $this->app->bind(SesionRepository::class, EloquentSesionRepository::class);

        $this->app->bind(BovedaDeContrasenas::class, BovedaCifrada::class);

        $this->app->singleton(VerificadorDeToken::class, fn ($app): VerificadorDeToken => new VerificadorJwks(
            $app->make(Http::class),
            $app->make(Cache::class),
            Config::string('keycloak.base_url'),
            Config::string('keycloak.realm'),
            Config::string('keycloak.client_id'),
            Config::string('keycloak.issuer'),
        ));

        $this->app->singleton(EmisorDeToken::class, fn ($app): EmisorDeToken => new KeycloakEmisorDeToken(
            $app->make(Http::class),
            $app->make(LoggerInterface::class),
            Config::string('keycloak.base_url'),
            Config::string('keycloak.realm'),
            Config::string('keycloak.client_id'),
            Config::string('keycloak.client_secret'),
            Config::integer('keycloak.timeout'),
        ));

        $this->app->singleton(
            DirectorioDeIdentidades::class,
            fn (): DirectorioDeIdentidades => new KeycloakAdmin(
                $this->app->make(Http::class),
                Config::string('keycloak.base_url'),
                Config::string('keycloak.realm'),
                Config::string('keycloak.client_id'),
                Config::string('keycloak.client_secret'),
                Config::integer('keycloak.timeout'),
            ),
        );

        $this->app->when(SolicitarDesafioHandler::class)
            ->needs('$maximoPorHora')
            ->give(fn (): int => Config::integer('identidad.desafios_por_hora'));

        // TEMPORAL, se va con el eco: la misma lista, para que un número que
        // recibe su código en la respuesta no quede además sin poder pedirlo,
        // ni le mande WhatsApp a quien tenga ese número de verdad.
        $this->app->when(SolicitarDesafioHandler::class)
            ->needs('$celularesDePrueba')
            ->give(fn (): array => self::numerosDePrueba());

        // TEMPORAL: ver EcoDeCodigoDePrueba.
        $this->app->singleton(EcoDeCodigoDePrueba::class, fn ($app): EcoDeCodigoDePrueba => new EcoDeCodigoDePrueba(
            $app->make(DesafioRepository::class),
            self::numerosDePrueba(),
            $app->environment(),
        ));

        $this->app->when(IniciarSesionHandler::class)
            ->needs('$diasDeSesion')
            ->give(fn (): int => Config::integer('identidad.dias_de_sesion'));
    }

    /**
     * TEMPORAL, se va con el eco. Se normalizan acá, así que un número mal
     * escrito revienta al arrancar en vez de no coincidir nunca.
     *
     * @return list<string> en E.164
     */
    private static function numerosDePrueba(): array
    {
        return array_values(array_map(
            static fn (string $numero): string => Celular::desdeLocalBoliviano(trim($numero))->e164(),
            array_filter(
                explode(',', Config::string('identidad.numeros_con_codigo_en_respuesta')),
                static fn (string $numero): bool => trim($numero) !== '',
            ),
        ));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom([
            database_path('migrations/maestros'),
            database_path('migrations/identidad'),
        ]);

        $this->loadRoutesFrom(base_path('src/Identidad/Presentation/Http/routes.php'));
        $this->loadRoutesFrom(base_path('src/Maestros/Presentation/Http/routes.php'));
        $this->loadRoutesFrom(base_path('src/Maestros/Presentation/Http/ingesta.php'));

        if ($this->app->runningInConsole()) {
            $this->commands([
                ImportarMaestrosCommand::class,
                ProductosSinSapCommand::class,
                PublicarSociosCommand::class,
                ConsumirCommand::class,
                PropiedadesSinEventoCommand::class,
                HabilitarPersonaCommand::class,
                DeshabilitarPersonaCommand::class,
                ConciliarIdentidadesCommand::class,
            ]);
        }
    }
}
