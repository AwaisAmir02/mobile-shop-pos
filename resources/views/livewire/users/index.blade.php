<?php

use App\Enums\LimitKey;
use App\Exceptions\UsageLimitReached;
use App\Livewire\Concerns\Toasts;
use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Support\BranchContext;
use App\Support\CourierNetwork;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] #[Title('Team')] class extends Component
{
    use Toasts;

    public ?int $editingId = null;

    public string $name = '';
    public string $email = '';
    public string $phone = '';
    public ?int $roleId = null;
    /** '' for every branch, a branch's id, 'several' (then $branchIds) or 'none' */
    public string $branchId = '';
    /** @var list<string> */
    public array $branchIds = [];

    /** Counts every opening of the form, so its dropdowns are drawn again with this person's role and branch instead of the last label. */
    public int $formKey = 0;

    public ?int $resettingId = null;
    public string $newPassword = '';
    public string $newPassword_confirmation = '';

    public function with(): array
    {
        $shopId = Auth::user()->shop_id;

        $multipleBranches = BranchContext::current()->hasMultipleBranches($shopId);

        return [
            'users' => User::where('shop_id', $shopId)->where('is_rider', false)->with(['role', 'branch'])->orderByDesc('is_owner')->orderBy('name')->get(),
            'roles' => Role::orderBy('name')->get(),
            // Someone with no branch yet can still be given one after the others were archived.
            'multipleBranches' => $multipleBranches = $multipleBranches || User::where('shop_id', $shopId)->whereJsonLength('branch_ids', 0)->exists(),
            'branches' => $multipleBranches ? BranchContext::current()->choicesFor(Auth::user()) : collect(),
            'branchNames' => $multipleBranches ? Branch::withoutGlobalScopes()->where('shop_id', $shopId)->pluck('name', 'id') : collect(),
            'mayGiveAll' => Auth::user()->allowedBranchIds() === null,
        ];
    }

    public function openCreate(): void
    {
        $this->resetForm();
        $this->formKey++;
        // Whoever adds them gives what they have; in a courier network the choice has to be made, so nobody sees a branch by accident.
        $this->branchId = match (true) {
            CourierNetwork::usedBy(Auth::user()->shop) => 'none',
            Auth::user()->allowedBranchIds() !== null => (string) BranchContext::current()->restrictedBranchId(),
            default => '',
        };
        $this->dispatch('open-modal', name: 'user-form');
    }

    public function openEdit(int $id): void
    {
        $user = User::where('shop_id', Auth::user()->shop_id)->where('is_rider', false)->findOrFail($id);

        $this->editingId = $user->id;
        $this->formKey++;
        $this->name = $user->name;
        $this->email = (string) $user->email;
        $this->phone = $user->phone ? '0'.substr($user->phone, 2) : '';
        $this->roleId = $user->role_id;
        $allowed = $user->allowedBranchIds();
        $this->branchIds = array_map('strval', $allowed ?? []);
        $this->branchId = match (true) {
            $allowed === null => '',
            $allowed === [] => 'none',
            count($allowed) > 1 => 'several',
            default => (string) $allowed[0],
        };

        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'user-form');
    }

    public function save(): void
    {
        $editingOwner = $this->editingId && User::find($this->editingId)?->is_owner;

        $this->email = trim($this->email);
        $normalizedPhone = PhoneNumber::isPakistaniMobile($this->phone) ? PhoneNumber::normalize($this->phone) : null;

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'required_without:phone', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->editingId)],
            'phone' => ['nullable', 'required_without:email', 'string', 'max:20', function ($attribute, $value, $fail) use ($normalizedPhone) {
                if ($normalizedPhone === null) {
                    $fail('Enter a Pakistani mobile number, e.g. 0300 1234567.');
                } elseif (User::where('phone', $normalizedPhone)->whereKeyNot($this->editingId)->exists()) {
                    $fail('This mobile number is already used by another login.');
                }
            }],
            'roleId' => [$editingOwner ? 'nullable' : 'required', 'integer', Rule::exists('roles', 'id')->where('shop_id', Auth::user()->shop_id)],
            'branchId' => ['nullable', 'string', 'max:20'],
            'branchIds' => ['array'],
        ]);

        $user = $this->editingId ? User::where('shop_id', Auth::user()->shop_id)->where('is_rider', false)->findOrFail($this->editingId) : null;
        $branches = User::branchAttributes($this->chosenBranches($user));

        if ($user !== null) {

            $user->update([
                'name' => $this->name,
                'email' => $this->email !== '' ? $this->email : null,
                'phone' => $normalizedPhone,
                'role_id' => $user->is_owner ? null : $this->roleId,
            ] + $branches);

            $this->toastSuccess('User updated.');
        } else {
            try {
                app(Entitlements::class)->ensureCanAdd(Auth::user()->shop, LimitKey::StaffUsers);
            } catch (UsageLimitReached $e) {
                $this->toastError($e->getMessage());

                return;
            }

            User::create([
                'shop_id' => Auth::user()->shop_id,
                'name' => $this->name,
                'email' => $this->email !== '' ? $this->email : null,
                'phone' => $normalizedPhone,
                'password' => Hash::make(str()->random(24)),
                'role_id' => $this->roleId,
                'is_owner' => false,
                'email_verified_at' => now(),
            ] + $branches);

            $this->toastSuccess('User created. Set their password from the reset action below.');
        }

        $this->dispatch('close-modal', name: 'user-form');
        $this->resetForm();
    }

    /**
     * The branches picked on the form, as User::allowedBranchIds() gives
     * them. Nobody can give a branch they can't see themselves, to someone
     * else or to their own login; leaving a person's as they were is fine.
     *
     * @return list<int>|null
     */
    protected function chosenBranches(?User $user): ?array
    {
        // The owner is never tied to a branch.
        if ($user?->is_owner) {
            return null;
        }

        $was = $user?->allowedBranchIds();
        $ids = match ($this->branchId) {
            '' => null,
            'none' => [],
            'several' => array_values(array_unique(array_map('intval', $this->branchIds))),
            default => [(int) $this->branchId],
        };

        // Where they already work stays first: it is where they start.
        if ($ids !== null && in_array($user?->branch_id, $ids, true)) {
            $ids = array_values(array_unique([$user->branch_id, ...$ids]));
        }

        if ($user !== null && $ids === $was && ! ($this->branchId === 'several' && $ids === [])) {
            return $was;
        }

        $mine = Auth::user()->allowedBranchIds();
        $open = BranchContext::current()->choicesFor(Auth::user())->pluck('id');

        $problem = match (true) {
            $this->branchId === 'several' && $ids === [] => 'Tick the branches they can see.',
            $ids === null && $mine !== null => 'You can only give the branches you can see yourself.',
            $ids !== null && collect($ids)->diff($open)->isNotEmpty() => $mine === null ? 'Choose one of your branches.' : 'You can only give the branches you can see yourself.',
            default => null,
        };

        if ($problem !== null) {
            throw ValidationException::withMessages(['branchId' => $problem]);
        }

        return $ids;
    }

    public function openResetPassword(int $id): void
    {
        $this->resettingId = $id;
        $this->reset(['newPassword', 'newPassword_confirmation']);
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'reset-password-form');
    }

    public function resetPassword(): void
    {
        $this->validate([
            'newPassword' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = User::where('shop_id', Auth::user()->shop_id)->where('is_rider', false)->findOrFail($this->resettingId);
        $user->update(['password' => Hash::make($this->newPassword)]);

        $this->toastSuccess("Password reset for {$user->loginLabel()}.");
        $this->dispatch('close-modal', name: 'reset-password-form');
        $this->reset(['resettingId', 'newPassword', 'newPassword_confirmation']);
    }

    public function delete(int $id): void
    {
        $user = User::where('shop_id', Auth::user()->shop_id)->where('is_rider', false)->findOrFail($id);

        if ($user->is_owner) {
            $this->toastError('The shop owner account cannot be deleted.');

            return;
        }

        if ($user->id === Auth::id()) {
            $this->toastError('You cannot delete your own account.');

            return;
        }

        $user->delete();
        $this->toastSuccess('User deleted.');
    }

    public function closeForm(): void
    {
        $this->dispatch('close-modal', name: 'user-form');
        $this->resetForm();
    }

    public function closeResetPasswordForm(): void
    {
        $this->dispatch('close-modal', name: 'reset-password-form');
        $this->reset(['resettingId', 'newPassword', 'newPassword_confirmation']);
        $this->resetErrorBag();
    }

    protected function resetForm(): void
    {
        $this->reset(['editingId', 'name', 'email', 'phone', 'roleId', 'branchId', 'branchIds']);
        $this->resetErrorBag();
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header>
            Team
            <x-slot:actions>
                <x-ui.button href="{{ route('settings.index') }}?tab=roles" wire:navigate variant="secondary" size="sm">Manage roles</x-ui.button>
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot>

    <x-billing.limit-notice limit="staff_users" />

    <div class="mb-5 flex justify-end">
        <x-ui.button wire:click="openCreate">
            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
            </svg>
            Add User
        </x-ui.button>
    </div>

    <x-ui.table stack :headers="$multipleBranches ? ['Name', 'Login', 'Role', 'Branch', ''] : ['Name', 'Login', 'Role', '']">
        @foreach ($users as $user)
            <x-ui.table-row wire:key="user-{{ $user->id }}">
                <x-ui.table-cell primary class="font-semibold text-ink">{{ $user->name }}</x-ui.table-cell>
                <x-ui.table-cell label="Login">{{ $user->loginLabel() }}</x-ui.table-cell>
                <x-ui.table-cell label="Role">
                    @if ($user->is_owner)
                        <x-ui.badge variant="brand">Owner · Full Access</x-ui.badge>
                    @else
                        <x-ui.badge>{{ $user->role?->name ?? 'No role' }}</x-ui.badge>
                    @endif
                </x-ui.table-cell>
                @if ($multipleBranches)
                    <x-ui.table-cell label="Branch">
                        @php($sees = $user->allowedBranchIds())
                        @if ($sees === [])
                            <x-ui.badge variant="warning">No branch yet</x-ui.badge>
                        @else
                            {{ $sees === null ? 'All branches' : collect($sees)->map(fn ($id) => $branchNames[$id] ?? null)->filter()->implode(', ') }}
                        @endif
                    </x-ui.table-cell>
                @endif
                <x-ui.table-cell actions align="right">
                    <x-ui.row-actions label="Actions for {{ $user->name }}">
                        @unless ($user->is_owner)
                            <x-ui.menu-item wire:click="openEdit({{ $user->id }})">Edit</x-ui.menu-item>
                        @endunless
                        <x-ui.menu-item wire:click="openResetPassword({{ $user->id }})">Reset Password</x-ui.menu-item>
                        @unless ($user->is_owner)
                            <x-ui.menu-divider />
                            <x-ui.menu-item danger wire:click="delete({{ $user->id }})" confirm="Delete {{ $user->name }}? This cannot be undone." confirm-label="Delete">Delete</x-ui.menu-item>
                        @endunless
                    </x-ui.row-actions>
                </x-ui.table-cell>
            </x-ui.table-row>
        @endforeach
    </x-ui.table>

    <x-ui.modal name="user-form" max-width="md">
        <form wire:submit="save" class="p-6">
            <h2 class="text-lg font-semibold text-ink">
                {{ $editingId ? 'Edit User' : 'Add User' }}
            </h2>

            <div class="mt-5 space-y-5">
                <x-ui.field label="Name" name="name" for="name">
                    <x-ui.input wire:model="name" id="name" autofocus />
                </x-ui.field>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <x-ui.field label="Email" name="email" for="email">
                        <x-ui.input wire:model="email" id="email" type="email" />
                    </x-ui.field>

                    <x-ui.field label="Mobile number" name="phone" for="phone" help="Email, mobile, or both — either can be used to log in">
                        <x-ui.input wire:model="phone" id="phone" type="tel" inputmode="tel" />
                    </x-ui.field>

                    <div wire:key="role-{{ $formKey }}">
                        <x-ui.field label="Role" name="roleId" for="roleId">
                            <x-ui.select wire:model="roleId" id="roleId">
                                <option value="">Select a role</option>
                                @foreach ($roles as $role)
                                    <option value="{{ $role->id }}">{{ $role->name }}</option>
                                @endforeach
                            </x-ui.select>
                        </x-ui.field>
                    </div>

                    @if ($multipleBranches)
                        <div wire:key="branch-{{ $formKey }}">
                            <x-ui.field label="Branch" name="branchId" for="branchId" help="They only see and record the work of the branches you choose, at Main too">
                                <x-ui.select wire:model.live="branchId" id="branchId">
                                    @if ($mayGiveAll || $branchId === '')<option value="">All branches</option>@endif
                                    @foreach ($branches as $branch)
                                        <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                                    @endforeach
                                    @if ($branches->count() > 1 || $branchId === 'several')<option value="several">More than one branch</option>@endif
                                    <option value="none">No branch yet</option>
                                </x-ui.select>
                            </x-ui.field>
                        </div>
                    @endif
                </div>

                @if ($multipleBranches && $branchId === 'several')
                    <fieldset class="space-y-2" data-branch-choices>
                        <legend class="mb-1 text-sm font-semibold text-ink">Branches they can see</legend>
                        @foreach ($branches as $branch)
                            <x-ui.checkbox wire:model="branchIds" value="{{ $branch->id }}" :label="$branch->name" wire:key="see-{{ $branch->id }}" />
                        @endforeach
                        <p class="text-xs text-ink-faint">They work in one at a time and switch at the top of the screen.</p>
                    </fieldset>
                @elseif ($multipleBranches && $branchId === 'none')
                    <p class="text-sm text-ink-faint" data-no-branch-note>They can sign in but see nothing until you choose a branch.</p>
                @endif

                @unless ($editingId)
                    <p class="text-sm text-ink-faint">
                        A temporary password is generated automatically — use "Reset Password" from the list afterward to set the one you'll share with them.
                    </p>
                @endunless
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" wire:click="closeForm">
                    Cancel
                </x-ui.button>

                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">
                    {{ $editingId ? 'Save Changes' : 'Add User' }}
                </x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="reset-password-form" max-width="sm">
        <form wire:submit="resetPassword" class="p-6">
            <h2 class="text-lg font-semibold text-ink">Reset Password</h2>
            <p class="mt-1 text-sm text-ink-faint">Sets a new password without needing the current one.</p>

            <div class="mt-5 space-y-5">
                <x-ui.field label="New Password" name="newPassword" for="newPassword">
                    <x-ui.input wire:model="newPassword" id="newPassword" type="password" autocomplete="new-password" />
                </x-ui.field>

                <x-ui.field label="Confirm Password" name="newPassword_confirmation" for="newPassword_confirmation">
                    <x-ui.input wire:model="newPassword_confirmation" id="newPassword_confirmation" type="password" autocomplete="new-password" />
                </x-ui.field>
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" wire:click="closeResetPasswordForm">
                    Cancel
                </x-ui.button>

                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="resetPassword">
                    Reset Password
                </x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
