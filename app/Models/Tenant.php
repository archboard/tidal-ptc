<?php

namespace App\Models;

use App\Enums\ActivityEvent;
use App\Enums\Role;
use App\Enums\Sis;
use App\Jobs\SyncBrokerOrigins;
use App\SisProviders\SisProvider;
use Carbon\CarbonImmutable;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Multitenancy\Models\Tenant as TenantBase;

/**
 * @property int $id
 * @property string $name
 * @property string $code
 * @property Collection<array-key, mixed> $sis_config
 * @property string $domain
 * @property string|null $custom_domain
 * @property int $plugin_downloads
 * @property int|null $school_limit
 * @property bool $allow_password_auth
 * @property bool $allow_oidc_login
 * @property string|null $subscription_started_at
 * @property string|null $subscription_expires_at
 * @property string|null $license
 * @property string|null $timezone
 * @property string|null $classlink_tenant_id
 * @property Sis|null $sis_provider
 * @property Collection<array-key, mixed> $smtp_config
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Course> $courses
 * @property-read int|null $courses_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, School> $schools
 * @property-read int|null $schools_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Section> $sections
 * @property-read int|null $sections_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Student> $students
 * @property-read int|null $students_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, User> $users
 * @property-read int|null $users_count
 *
 * @method static \Spatie\Multitenancy\TenantCollection<int, static> all($columns = ['*'])
 * @method static \Database\Factories\TenantFactory factory($count = null, $state = [])
 * @method static \Spatie\Multitenancy\TenantCollection<int, static> get($columns = ['*'])
 * @method static Builder<static>|Tenant newModelQuery()
 * @method static Builder<static>|Tenant newQuery()
 * @method static Builder<static>|Tenant query()
 * @method static Builder<static>|Tenant whereAllowOidcLogin($value)
 * @method static Builder<static>|Tenant whereAllowPasswordAuth($value)
 * @method static Builder<static>|Tenant whereCreatedAt($value)
 * @method static Builder<static>|Tenant whereCustomDomain($value)
 * @method static Builder<static>|Tenant whereDomain($value)
 * @method static Builder<static>|Tenant whereId($value)
 * @method static Builder<static>|Tenant whereLicense($value)
 * @method static Builder<static>|Tenant whereName($value)
 * @method static Builder<static>|Tenant whereSisConfig($value)
 * @method static Builder<static>|Tenant whereSisProvider($value)
 * @method static Builder<static>|Tenant whereSmtpConfig($value)
 * @method static Builder<static>|Tenant whereSubscriptionExpiresAt($value)
 * @method static Builder<static>|Tenant whereSubscriptionStartedAt($value)
 * @method static Builder<static>|Tenant whereTimezone($value)
 * @method static Builder<static>|Tenant whereUpdatedAt($value)
 *
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Activity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 *
 * @method static Builder<static>|Tenant wherePluginDownloads($value)
 * @method static Builder<static>|Tenant whereSchoolLimit($value)
 * @method static Builder<static>|Tenant whereCode($value)
 * @method static Builder<static>|Tenant whereClasslinkTenantId($value)
 *
 * @mixin \Eloquent
 */
final class Tenant extends TenantBase
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    use LogsActivity;

    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(function (Tenant $tenant) {
            $tenant->code ??= self::generateCode();
        });

        self::saved(function (Tenant $tenant) {
            if ($tenant->wasRecentlyCreated || $tenant->wasChanged(['domain', 'custom_domain', 'license'])) {
                $tenant->syncBrokerOrigins($tenant->getPrevious() + $tenant->getAttributes());
            }
        });

        self::deleted(fn (Tenant $tenant) => $tenant->syncBrokerOrigins($tenant->getAttributes(), true));
    }

    /**
     * Registers this tenant's origins with the auth broker, and unregisters any it no longer uses.
     * Cloud only, and only once the broker is configured.
     *
     * @param  array<string, mixed>  $before  Attributes as they were before the save.
     */
    private function syncBrokerOrigins(array $before, bool $deleted = false): void
    {
        $broker = config('services.auth_broker');
        $license = $this->license;

        if (! config('app.cloud') || ! $broker['url'] || ! $broker['machine_token'] || ! $license) {
            return;
        }

        $current = $deleted ? [] : $this->brokerOrigins();

        SyncBrokerOrigins::dispatch($license, $current, array_values(array_diff(self::originsFrom($before), $current)))
            ->afterCommit();
    }

    /**
     * The origins this tenant signs in from through the auth broker.
     *
     * @return array<int, string>
     */
    public function brokerOrigins(): array
    {
        return self::originsFrom($this->getAttributes());
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<int, string>
     */
    private static function originsFrom(array $attributes): array
    {
        return collect([$attributes['domain'] ?? null, $attributes['custom_domain'] ?? null])
            ->filter()
            ->map(fn (string $host) => "https://{$host}")
            ->values()
            ->all();
    }

    /**
     * A unique four character code districts enter on the root domain to find their login page.
     */
    public static function generateCode(): string
    {
        do {
            $code = Str::upper(Str::random(4));
        } while (self::query()->where('code', $code)->exists());

        return $code;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->logExcept(['updated_at', 'sis_config', 'smtp_config'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $event) => ActivityEvent::from($event)->description());
    }

    protected $casts = [
        'sis_provider' => Sis::class,
        'sis_config' => 'encrypted:collection',
        'smtp_config' => 'encrypted:collection',
        'allow_password_auth' => 'boolean',
        'school_limit' => 'integer',
    ];

    /** @return Attribute<string, string> */
    protected function domain(): Attribute
    {
        return Attribute::make(
            get: function ($value): string {
                $domain = $value ?? request()->host();

                return Str::of($domain)
                    ->replaceStart('https://', '')
                    ->replaceStart('http://', '')
                    ->toString();
            },
            set: function ($value): string {
                return Str::of($value ?? '')
                    ->replaceStart('https://', '')
                    ->replaceStart('http://', '')
                    ->toString();
            }
        );
    }

    /** @return Attribute<Collection<array-key, mixed>, Collection<array-key, mixed>|array<array-key, mixed>> */
    protected function sisConfig(): Attribute
    {
        return Attribute::get(fn ($value) => $this->castSisConfig($value));
    }

    /** @return Collection<array-key, mixed> */
    protected function castSisConfig(mixed $value): Collection
    {
        return $value ? $this->castAttribute('sis_config', $value) : collect();
    }

    /** @return Attribute<Collection<array-key, mixed>, Collection<array-key, mixed>|array<array-key, mixed>> */
    protected function smtpConfig(): Attribute
    {
        return Attribute::get(fn ($value) => $this->castSmtpConfig($value));
    }

    /** @return Collection<array-key, mixed> */
    protected function castSmtpConfig(mixed $value): Collection
    {
        return $value
            ? $this->castAttribute('smtp_config', $value)
            : collect([
                'host' => null,
                'port' => null,
                'username' => null,
                'password' => null,
                'from_name' => null,
                'from_address' => null,
                'encryption' => null,
            ]);
    }

    /** @return HasMany<School, $this> */
    public function schools(): HasMany
    {
        return $this->hasMany(School::class);
    }

    /**
     * Makes exactly the given schools active and deactivates the rest.
     *
     * @param  array<int, int|string>  $schoolIds
     */
    public function activateSchools(array $schoolIds): void
    {
        $this->schools()->whereIn('id', $schoolIds)->update(['active' => true]);
        $this->schools()->whereNotIn('id', $schoolIds)->update(['active' => false]);
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** @return HasMany<Student, $this> */
    public function students(): HasMany
    {
        return $this->hasMany(Student::class);
    }

    /** @return HasMany<Course, $this> */
    public function courses(): HasMany
    {
        return $this->hasMany(Course::class);
    }

    /** @return HasMany<Section, $this> */
    public function sections(): HasMany
    {
        return $this->hasMany(Section::class);
    }

    public static function fromRequest(Request $request): ?Tenant
    {
        return self::getByHost($request->host());
    }

    public static function fromRequestAndFallback(Request $request): Tenant
    {
        return self::fromRequest($request) ?? new self([
            'domain' => $request->host(),
            'sis_provider' => Sis::PS,
        ]);
    }

    public static function getByHost(string $host): ?Tenant
    {
        return self::query()
            ->where('domain', $host)
            ->orWhere(function (Builder $builder) use ($host) {
                $builder->whereNotNull('custom_domain')
                    ->where('custom_domain', $host);
            })
            ->first();
    }

    public function hasDistrictAdmin(): bool
    {
        return $this->users()->whereIs(Role::DISTRICT_ADMIN->value)->exists();
    }

    /**
     * Signed links that let a new cloud district install the plugin and run the setup wizard.
     * They're signed relative to the path so they only resolve on this tenant's domain.
     *
     * @return array{setup_url: string, plugin_url: string}
     */
    public function setupLinks(): array
    {
        $expiresAt = now()->addDays(14);
        $link = fn (string $route): string => "https://{$this->domain}"
            .URL::temporarySignedRoute($route, $expiresAt, ['tenant' => $this->id], absolute: false);

        return [
            'setup_url' => $link('setup'),
            'plugin_url' => $link('setup.plugin'),
        ];
    }

    /**
     * Permanently deletes the district and everything it owns. Most tables cascade from the
     * tenant's foreign key; the rest only reference the tenant or its users loosely.
     */
    public function purge(): void
    {
        DB::transaction(function () {
            // ponytail: query builder, the models' global tenant/school scopes don't apply here
            $userIds = DB::table('users')->where('tenant_id', $this->id)->select('id');

            DB::table('sessions')->whereIn('user_id', $userIds)->delete();
            DB::table('assigned_roles')->where('entity_type', 'user')->whereIn('entity_id', $userIds)->delete();
            DB::table('permissions')->where('entity_type', 'user')->whereIn('entity_id', $userIds)->delete();
            DB::table('activity_log')
                ->where('tenant_id', $this->id)
                ->orWhere(fn (QueryBuilder $query) => $query->where('subject_type', 'tenant')->where('subject_id', $this->id))
                ->delete();

            activity()->withoutLogging(fn () => $this->delete());
        });
    }

    public function installed(): bool
    {
        return $this->getSisProvider()?->configured() ?? false;
    }

    public function getSisProvider(): ?SisProvider
    {
        return $this->sis_provider?->getProvider($this);
    }

    public function getSchoolFromSisId(School|string $sisId): School
    {
        if ($sisId instanceof School) {
            return $sisId;
        }

        /** @var School $school */
        $school = $this->schools()
            ->where('sis_id', $sisId)
            ->firstOrFail();

        return $school;
    }

    public function getConfigKey(string $configKey, ?string $key, mixed $defaultValue = null): mixed
    {
        return Arr::get(
            $this->$configKey,
            $key === null ? null : Str::replace("{$configKey}.", '', $key),
            $defaultValue
        );
    }

    public function setConfigKey(string $configKey, ?string $key, mixed $value): static
    {
        $this->$configKey = [
            ...$this->$configKey,
            ($key === null ? '' : Str::replace("{$configKey}.", '', $key)) => $value,
        ];

        return $this;
    }

    public function getInstallationFieldValue(?string $key): mixed
    {
        return $this->getConfigFieldValue('sis_config', $key);
    }

    public function getConfigFieldValue(string $configKey, ?string $key = null): mixed
    {
        if (is_string($key) && Str::contains($key, '.')) {
            [$configKey, $key] = explode('.', $key);

            return $this->getConfigFieldValue($configKey, $key);
        }

        return $this->$configKey->get($key);
    }
}
