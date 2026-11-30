<?php

namespace App\Livewire\Forms\Admin\Business;

use App\Models\Admin;
use App\Models\Business;
use App\Models\BusinessUser;
use App\Models\Country;
use App\Models\Invitation;
use App\Notifications\BusinessInvitation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Validate;
use Livewire\Form;
use Livewire\WithFileUploads;

class CreateBusinessForm extends Form
{
    use WithFileUploads;

    public ?Business $business;

    #[Validate('required|min:5')]
    public $name;

    #[Validate('required|exists:business_categories,id', 'category')]
    public $category_id;

    #[Validate('required|exists:world_countries,id', 'country')]
    public $country_id;

    #[Validate('required')]
    public $phone;

    #[Validate('required')]
    public $address;

    public $email;

    #[Validate('nullable|max:500')]
    public $about;

    public $owner_name;

    public $owner_email;

    public $owner_phone;

    public $owner_address;

    public $logo;

    public $banners = [];

    public function setBusiness(Business $business)
    {
        $this->business = $business;

        $this->name = $business->name;

        $this->category_id = $business->category_id;

        $this->country_id = $business->country_id;

        $this->address = $business->address;

        $this->email = $business->email;

        $this->phone = $business->phone;

        $this->about = $business->about;
    }

    public function store(): bool
    {
        $this->normalizeOptionalFields();

        $this->validate(array_merge($this->getRules(), [
            'email' => [
                'required',
                'email',
                Rule::unique('businesses', 'email'),
            ],
            'phone' => [
                'required',
                Rule::unique('businesses', 'phone'),
            ],
            'banners' => 'nullable|array',
            'banners.*' => 'nullable|image|max:5120',
            'logo' => 'required|image|max:5120',
            'owner_name' => 'required|string|min:2',
            'owner_email' => [
                'required',
                'email',
                Rule::unique('business_users', 'email'),
            ],
            'owner_phone' => [
                'required',
                Rule::unique('business_users', 'phone'),
            ],
            'owner_address' => 'nullable|string',
        ]));

        $country = Country::query()->select('id', 'code')->find($this->country_id);
        if (! $country?->code) {
            throw ValidationException::withMessages([
                'country_id' => __('Please select a valid country.'),
            ]);
        }

        $owner = null;
        $invitation = null;

        DB::beginTransaction();

        try {
            $business = Business::create([
                ...$this->only([
                    'name',
                    'category_id',
                    'country_id',
                    'phone',
                    'address',
                    'email',
                    'about',
                ]),
                'number_of_shops' => 0,
                'slug' => generateBusinessSlug($country->code, $this->name),
            ]);

            if (! $this->logo) {
                throw ValidationException::withMessages([
                    'logo' => __('Logo is required. Please upload a logo image.'),
                ]);
            }

            $business
                ->addMedia($this->logo)
                ->usingName($this->logo->getClientOriginalName())
                ->toMediaCollection('logo');

            foreach ($this->banners as $banner) {
                if (! $banner) {
                    continue;
                }

                $business
                    ->addMedia($banner)
                    ->usingName($banner->getClientOriginalName())
                    ->toMediaCollection('banners');
            }

            $owner = BusinessUser::create([
                'name' => $this->owner_name,
                'email' => $this->owner_email,
                'phone' => $this->owner_phone,
                'address' => $this->owner_address,
                'country_id' => $this->country_id,
                'password' => Str::random(12),
                'username' => generateUsername(new BusinessUser, explode('@', $this->owner_email)[0]),
                'business_id' => $business->id,
            ]);

            $owner->syncRoles(['business_owner']);

            $invitation = Invitation::create([
                'invitee_id' => $owner->id,
                'invitee_type' => BusinessUser::class,
                'invitor_id' => auth('admins')->user()->id,
                'invitor_type' => Admin::class,
                'expires_at' => now()->addDays(2),
                'token' => Str::random(64),
            ]);

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();

            throw $e;
        } catch (QueryException $e) {
            DB::rollBack();
            report($e);

            if ($this->isUniqueConstraintFailure($e)) {
                throw ValidationException::withMessages([
                    'email' => __('A business or owner with this email/phone already exists (including deleted records). Use different details.'),
                ]);
            }

            throw ValidationException::withMessages([
                'name' => __('Failed to create business. Please check your details and try again.'),
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            report($e);

            throw ValidationException::withMessages([
                'name' => __('Failed to create business: :message', [
                    'message' => Str::limit($e->getMessage(), 160),
                ]),
            ]);
        }

        try {
            $owner->notifyNow(new BusinessInvitation($invitation));
        } catch (\Throwable $e) {
            report($e);
            $this->addError('owner_email', __('Business created, but the password setup email could not be sent.'));
        }

        notify()->success(__('Business successfully created!'));

        try {
            $this->reset();
        } catch (\Throwable $e) {
            report($e);
        }

        return true;
    }

    public function update()
    {
        $this->normalizeOptionalFields();

        $this->validate(array_merge($this->getRules(), [
            'email' => [
                'required',
                'email',
                Rule::unique('businesses', 'email')->ignore($this->business->id),
            ],
            'phone' => [
                'required',
                Rule::unique('businesses', 'phone')->ignore($this->business->id),
            ],
            'banners' => 'nullable|array',
            'banners.*' => 'nullable|image|max:5120',
            'logo' => 'nullable|image|max:5120',
        ]));

        $this->business->update(
            $this->only([
                'name',
                'category_id',
                'country_id',
                'phone',
                'address',
                'email',
                'about',
            ])
        );

        if (! is_null($this->logo)) {
            $this->business
                ->addMedia($this->logo)
                ->usingName($this->logo->getClientOriginalName())
                ->toMediaCollection('logo');
        }

        notify()->success(__('Business successfully updated!'));
    }

    protected function normalizeOptionalFields(): void
    {
        foreach (['about', 'owner_address'] as $field) {
            if ($this->{$field} === '' || $this->{$field} === false) {
                $this->{$field} = null;
            }
        }
    }

    protected function isUniqueConstraintFailure(QueryException $e): bool
    {
        $message = Str::lower($e->getMessage());

        return str_contains($message, 'unique')
            || str_contains($message, 'duplicate')
            || (string) $e->getCode() === '23000';
    }
}
