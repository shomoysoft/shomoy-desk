<?php

namespace App\Filament\Forms;

use App\Models\Client;
use App\Models\Contact;
use App\Models\Lead;
use App\Services\KnownContacts;
use App\Support\Country;
use App\Support\PhoneNumber;
use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * How to reach someone: country, phone numbers and email, with a warning when we already know them.
 */
class ReachFields
{
    public static function country(?string $default = null): Select
    {
        return Select::make('country')->options(fn () => Country::options())->default($default ?? Country::DEFAULT)
            ->required()->searchable()->native(false)->live()
            ->helperText('Changes by itself when a number starts with + and a country code.');
    }

    /** Any style is accepted. It is looked up as soon as it is typed, and saved with + and the country code. */
    public static function number(string $name): TextInput
    {
        return TextInput::make($name)->tel()->telRegex('/^.*$/su')->maxLength(30)
            ->live(onBlur: true)
            ->afterStateUpdated(function (Get $get, Set $set, ?string $state) use ($name): void {
                $set('number_checked', false);

                // The phone number decides; the WhatsApp number only when there is no phone number.
                if (($name === 'phone' || blank($get('phone'))) && $detected = PhoneNumber::country($state, $get('country'))) {
                    $set('country', $detected);
                }
            })
            ->helperText(function (Get $get, ?string $state): ?string {
                $number = PhoneNumber::international($state, $get('country'));

                return $number && $number !== $state ? "Saved as {$number} (".Country::name(PhoneNumber::country($number, $get('country'))).')' : null;
            })
            ->rules([fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                if (filled($value) && ! PhoneNumber::international($value, $get('country'))) {
                    $fail('This is not a complete phone number for '.Country::name($get('country') ?: Country::DEFAULT).'. Enter one number, and start with + and the country code if it is from another country.');
                }
            }]);
    }

    public static function email(): TextInput
    {
        return TextInput::make('email')->email()->maxLength(255)
            ->live(onBlur: true)
            ->afterStateUpdated(fn (Set $set) => $set('number_checked', false));
    }

    /**
     * Warns before the same business is added again. Saving needs a tick, because one person can own two businesses.
     *
     * @param  Lead|Client|null  $business  The business of a contact person
     */
    public static function known(Lead|Client|null $business = null): Group
    {
        $owners = function (Get $get, ?Model $record) use ($business): Collection {
            // The form can be inside that of something else, such as a new client while adding a project.
            $record = $record instanceof Lead || $record instanceof Client || $record instanceof Contact ? $record : null;
            $business ??= $record instanceof Contact ? null : $record;

            return KnownContacts::owners(
                ['phone' => $get('phone'), 'whatsapp' => $get('whatsapp'), 'email' => $get('email')],
                $get('country'),
                $business,
                $record,
            );
        };

        return Group::make([
            Callout::make('This phone number or email is already in the system')->warning()
                ->description(fn (Get $get, ?Model $record) => KnownContacts::describe($owners($get, $record))),
            Checkbox::make('number_checked')->label('I checked: this is not a duplicate, save it anyway')
                ->accepted()
                ->validationMessages(['accepted' => 'This phone number or email is already in the system. Tick this only if it is not a duplicate.'])
                ->dehydrated(false),
        ])->visible(fn (Get $get, ?Model $record) => $owners($get, $record)->isNotEmpty())->columnSpanFull();
    }
}
