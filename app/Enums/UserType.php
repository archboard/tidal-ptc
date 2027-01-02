<?php

namespace App\Enums;

use App\Enums\Traits\Collectable;
use App\Enums\Traits\HasOptions;
use App\Exceptions\UnknownPersonaException;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Intrfce\LaravelFrontendEnums\Attributes\PublishEnum;

#[PublishEnum]
enum UserType: string
{
    use Collectable;
    use HasOptions;

    case staff = 'staff';
    case guardian = 'guardian';
    case student = 'student';

    public function label(): string
    {
        return match ($this) {
            self::staff => __('Staff'),
            self::guardian => __('Contact/Guardian'),
            self::student => __('Student'),
        };
    }

    /**
     * User types that can log in with a password. Students only sign in through the SIS.
     *
     * @return array<int, array{label: string, value: string}>
     */
    public static function passwordSelectOptions(): array
    {
        return array_values(array_filter(
            self::selectOptions(),
            fn (array $option) => $option['value'] !== self::student->value,
        ));
    }

    /** @param Collection<array-key, mixed> $data */
    public static function fromData(Collection $data): UserType
    {
        /** @var string|null $persona */
        $persona = $data->get('persona', $data->get('usertype'));

        return match ($persona) {
            'student' => self::student,
            'staff', 'teacher' => self::staff,
            'guardian', 'parent' => self::guardian,
            default => throw new UnknownPersonaException,
        };
    }

    /** @param Collection<array-key, mixed> $data */
    public function getSisKeyFromData(Collection $data): string
    {
        $tenant = Tenant::current() ?? new Tenant;
        // Never fall back from usersDCID to dcid: for staff they identify different records,
        // and the user can remove attributes from an OpenID request
        $id = $this === self::staff
            ? $data->get('usersDCID') ?? $data->get('ps_dcid')
            : $data->get('ps_dcid') ?? $data->get('dcid');

        abort_if(blank($id), 403);

        return "{$tenant->id}|{$this->value}|{$id}";
    }

    public function getSisKeyFromSisId(string|int $sisId): string
    {
        $tenant = Tenant::current() ?? new Tenant;

        return "{$tenant->id}|{$this->value}|{$sisId}";
    }
}
