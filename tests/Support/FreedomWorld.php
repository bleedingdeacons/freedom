<?php

declare(strict_types=1);

namespace Freedom\Tests\Support;

use Fellowship\Auth\AudienceRegistry;
use Fellowship\Auth\DeviceCodeStore;
use Fellowship\Auth\IdentityBroker;
use Fellowship\Auth\StateStore;
use Fellowship\Auth\VerifiedIdentity;
use Fellowship\Core\RateLimiter;
use Fellowship\Devices\MemberGate;
use Fellowship\Tests\Support\InMemoryFirebaseDevices;
use Fellowship\Tests\Support\StubProvider;
use Freedom\Applications\Application;
use Freedom\Auth\FreedomAudience;
use Freedom\Auth\Pkce;
use Freedom\Auth\SignInContext;
use Freedom\Config\ConfigEditor;
use Freedom\Config\ValueSealer;
use Freedom\Auth\ClientSecrets;
use Fellowship\Auth\AudienceProviders;
use Guardian\Credentials\CredentialStore;
use Guardian\Providers\OAuthProvider;
use Freedom\Rest\ConfigController;
use Freedom\Rest\SignInController;
use Freedom\Rest\TabletController;
use Freedom\Tablets\CurrentTablet;
use Freedom\Tablets\DeviceIdHasher;
use Freedom\Tablets\Enrolment;
use Freedom\Tablets\TabletAudit;
use Freedom\Tablets\TabletGate;
use Freedom\Tablets\TabletTokenMinter;
use Guardian\ProviderRegistry;
use Principle\Purpose;
use Principle\Storage\Cipher;
use Principle\Testing\TestDevice;
use RuntimeException;
use Scrutiny\Testing\Doubles\SpyAuditLogger;
use Unity\Testing\Doubles\InMemoryMemberRepository;
use Unity\Testing\Doubles\MemberStub;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The whole of Freedom, built once per test over in-memory stores — with
 * Fellowship's real broker, member gate and code store behind it.
 *
 * <b>Fellowship's pieces are real on purpose.</b> The seam between the two
 * plugins is what is most likely to go wrong — an audience Fellowship
 * does not consult, a code it will not redeem, a session it will not
 * accept — and a fake broker would agree with whatever Freedom assumed.
 * Only Fellowship's device store is a double, and it is Fellowship's own.
 *
 * A class rather than file-level helpers because every Pest file in this
 * namespace sees every other file's functions: one object avoids a dozen
 * prefixed helper names.
 */
final class FreedomWorld
{
    public const MEMBER = 'member@example.org';
    public const TABLET_ACCOUNT = 'tablets@example.org';
    public const CALLBACK = 'org.example.register.freedom://auth';
    public const DEVICE = 'android-0001';

    public InMemoryMemberRepository $members;
    public MemberGate $memberGate;
    /** Link's devices on Firebase, as the broker finds them from a phone's ID token. */
    public InMemoryFirebaseDevices $linkDevices;
    public StateStore $states;
    public DeviceCodeStore $codes;
    public StubProvider $google;

    /** What Fellowship builds when an application brings its own Google client. */
    public StubProvider $ownGoogle;

    /** @var list<string> The client id of every own-client provider built, in order. */
    public array $ownClientsBuilt = [];

    public ClientSecrets $secrets;
    public IdentityBroker $broker;
    public AudienceRegistry $audiences;

    public InMemoryApplicationRepository $applications;
    public InMemoryCommonAccountRepository $accounts;
    public InMemoryTabletRepository $tablets;
    public InMemoryValueRepository $values;
    public SpyAuditLogger $auditLogger;
    public TabletGate $gate;
    public TabletTokenMinter $minter;
    public DeviceIdHasher $hasher;
    public Cipher $cipher;
    public ConfigEditor $editor;
    public CurrentTablet $currentTablet;
    public Enrolment $enrolment;
    public TabletAudit $audit;

    public SignInController $signIn;
    public ConfigController $config;
    public TabletController $tablet;

    public Application $app;

    public function __construct()
    {
        $this->members = new InMemoryMemberRepository([
            new MemberStub(id: 7, anonymousName: 'Dave P', personalEmail: self::MEMBER),
        ]);
        $this->memberGate = new MemberGate($this->members);

        // Fellowship.
        $this->linkDevices = new InMemoryFirebaseDevices();
        $this->states = new StateStore();
        $this->codes = new DeviceCodeStore();
        $this->google = new StubProvider('google', serverSide: true);
        $providers = new ProviderRegistry();
        $providers->register($this->google);
        $this->audiences = new AudienceRegistry();
        $this->ownGoogle = new StubProvider('google', serverSide: true);
        $this->broker = new IdentityBroker(
            $this->audiences,
            $providers,
            $this->states,
            $this->codes,
            $this->linkDevices,
            new AudienceProviders($providers, function (string $name, CredentialStore $credentials): ?OAuthProvider {
                $this->ownClientsBuilt[] = $credentials->getClientId($name);

                return $this->ownGoogle;
            }),
        );

        // Freedom.
        $this->applications = new InMemoryApplicationRepository();
        $this->accounts = new InMemoryCommonAccountRepository();
        $this->tablets = new InMemoryTabletRepository();
        $this->values = new InMemoryValueRepository();
        $this->auditLogger = new SpyAuditLogger();
        $this->audit = new TabletAudit($this->auditLogger);
        $this->gate = new TabletGate($this->memberGate, $this->accounts);
        $this->minter = new TabletTokenMinter();
        $this->hasher = new DeviceIdHasher();
        $this->cipher = Cipher::forSite(ConfigEditor::CIPHER_LABEL);
        $this->editor = new ConfigEditor($this->applications, $this->values, $this->cipher);
        $this->enrolment = new Enrolment($this->tablets, $this->minter, $this->audit);
        $this->currentTablet = new CurrentTablet($this->tablets, $this->applications, $this->minter, $this->gate, $this->broker);

        $this->secrets = new ClientSecrets();
        $this->broker->registerAudience(new FreedomAudience($this->applications, $this->gate, $this->secrets));

        $limiter = new RateLimiter();
        $this->signIn = new SignInController($this->applications, $this->broker, $this->gate, $this->enrolment, $this->hasher, $this->minter, $limiter);
        $this->config = new ConfigController($this->currentTablet, $this->values, $this->editor, new ValueSealer(), $limiter);
        $this->tablet = new TabletController($this->currentTablet, $this->tablets, $this->audit);

        // Members allowed, so the sign-in tests can use a member's account;
        // MemberAccountsTest covers an application that does not allow them.
        $this->app = $this->applications->add('register', self::CALLBACK, allowLoopback: true, acceptFellowshipSessions: false, allowMemberAccounts: true);
        $this->accounts->add($this->app->id, self::TABLET_ACCOUNT, 'Register tablets', 1, 1_700_000_000);
    }

    /** Re-read the application after a revision or a switch changed it. */
    public function app(): Application
    {
        return $this->applications->findById($this->app->id) ?? throw new RuntimeException('application gone');
    }

    // ── Requests ──────────────────────────────────────────────────────

    /** @param array<string, mixed> $params */
    public function request(array $params = [], string $token = '', array $headers = []): WP_REST_Request
    {
        $request = new WP_REST_Request();

        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }

        if ($token !== '') {
            $request->set_header('authorization', 'Bearer ' . $token);
        }

        foreach ($headers as $name => $value) {
            $request->set_header($name, $value);
        }

        return $request;
    }

    // ── Keys ──────────────────────────────────────────────────────────

    /** The tablet's public key, as it enrols with it. */
    public static function publicKey(): string
    {
        return self::device()->publicKey()->toBase64();
    }

    /**
     * Open a sealed value as the tablet would.
     *
     * @param array<string, mixed> $sealed
     *
     * @return array<string, mixed>
     */
    public static function open(array $sealed): array
    {
        return (array) json_decode((string) self::device()->open($sealed, Purpose::FREEDOM_VALUE), true);
    }

    private static function device(): TestDevice
    {
        static $device = null;

        return $device ??= TestDevice::generate();
    }

    // ── Journeys ──────────────────────────────────────────────────────

    /**
     * A browser sign-in, start to exchange, as the app would make it.
     *
     * @param array<string, mixed> $overrides Exchange parameters to replace.
     */
    public function signInThroughBrowser(string $email = self::MEMBER, string $deviceId = self::DEVICE, array $overrides = []): WP_REST_Response|\WP_Error
    {
        $verifier = str_repeat('v', 64);
        $code = $this->codes->issue(
            new VerifiedIdentity($email, 'google', 'sub-' . $email),
            FreedomAudience::NAME,
            (new SignInContext($this->app->slug, Pkce::challengeFor($verifier)))->encode(),
        );

        return $this->signIn->exchange($this->request($overrides + [
            'application'   => $this->app->slug,
            'code'          => $code,
            'code_verifier' => $verifier,
            'device_id'     => $deviceId,
            'public_key'    => self::publicKey(),
            'label'         => 'Register tablet',
            'platform'      => 'android',
            'model'         => 'SM-X200',
            'app_version'   => '1.3.0',
        ]));
    }

    /** Enrol a tablet and answer its token. */
    public function enrolledToken(string $email = self::MEMBER, string $deviceId = self::DEVICE): string
    {
        $response = $this->signInThroughBrowser($email, $deviceId);
        if (!$response instanceof WP_REST_Response) {
            throw new RuntimeException('Enrolment failed: ' . $response->get_error_code());
        }

        return (string) ((array) $response->get_data())['token'];
    }

    /** Sign a Link phone in on Firebase and answer the ID token it would hand over. */
    public function linkToken(string $email = self::MEMBER): string
    {
        return $this->linkDevices->add(7, $email);
    }
}
