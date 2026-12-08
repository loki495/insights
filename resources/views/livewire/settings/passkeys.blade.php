<?php

use Illuminate\Support\Collection;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Passkey;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

new class extends Component
{
    /** @var list<array{id: int, name: string, authenticator: string|null, created_at_diff: string, last_used_at_diff: string|null}> */
    #[Locked]
    public array $passkeys = [];

    public bool $showDeleteModal = false;

    #[Locked]
    public ?int $deletingPasskeyId = null;

    #[Locked]
    public string $deletingPasskeyName = '';

    public function mount(): void
    {
        $this->loadPasskeys();
    }

    /**
     * Load the signed-in user's own passkeys.
     */
    public function loadPasskeys(): void
    {
        /** @var Collection<int, Passkey> $passkeys */
        $passkeys = auth()->user()->passkeys()->latest()->get();

        $this->passkeys = $passkeys
            ->map(fn (Passkey $passkey): array => [
                'id' => $passkey->id,
                'name' => $passkey->name,
                'authenticator' => $passkey->authenticator,
                'created_at_diff' => (string) $passkey->created_at?->diffForHumans(),
                'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
            ])
            ->all();
    }

    /**
     * Open the delete confirmation for one of the user's own passkeys; any other id is ignored.
     */
    public function confirmDelete(int $passkeyId): void
    {
        if (! $this->passwordIsConfirmed()) {
            return;
        }

        $passkey = auth()->user()->passkeys()->find($passkeyId);

        if ($passkey === null) {
            return;
        }

        $this->deletingPasskeyId = $passkey->id;
        $this->deletingPasskeyName = $passkey->name;
        $this->showDeleteModal = true;
    }

    public function deletePasskey(DeletePasskey $deletePasskey): void
    {
        if ($this->deletingPasskeyId === null || ! $this->passwordIsConfirmed()) {
            return;
        }

        $user = auth()->user();
        $passkey = $user->passkeys()->find($this->deletingPasskeyId);

        if ($passkey !== null) {
            $deletePasskey($user, $passkey);
        }

        $this->closeDeleteModal();
        $this->loadPasskeys();
    }

    /**
     * Livewire actions run through /livewire/update, where the route's password.confirm middleware does
     * not apply, so the same timeout check is repeated here and sends the user to confirm again.
     */
    private function passwordIsConfirmed(): bool
    {
        $confirmedAt = (int) session('auth.password_confirmed_at', 0);

        if (time() - $confirmedAt <= (int) config('auth.password_timeout', 10800)) {
            return true;
        }

        session()->put('url.intended', route('settings.passkeys'));
        $this->redirectRoute('password.confirm', navigate: true);

        return false;
    }

    public function closeDeleteModal(): void
    {
        $this->showDeleteModal = false;
        $this->deletingPasskeyId = null;
        $this->deletingPasskeyName = '';
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <x-settings.layout :heading="__('Passkeys')" :subheading="__('Manage your passkeys for passwordless sign-in')">
        <div class="mt-6 space-y-6">
            <div class="overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                @forelse ($passkeys as $passkey)
                    <div wire:key="passkey-{{ $passkey['id'] }}" class="flex items-center justify-between p-4 {{ ! $loop->last ? 'border-b border-zinc-200 dark:border-zinc-700' : '' }}">
                        <div class="flex items-center gap-4">
                            <div class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-zinc-100 dark:bg-zinc-800">
                                <flux:icon.key class="size-5 text-zinc-500 dark:text-zinc-400" />
                            </div>
                            <div class="space-y-1">
                                <div class="flex items-center gap-2.5">
                                    <p class="font-medium tracking-tight">{{ $passkey['name'] }}</p>
                                    @if ($passkey['authenticator'])
                                        <flux:badge size="sm">{{ $passkey['authenticator'] }}</flux:badge>
                                    @endif
                                </div>
                                <p class="text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ __('Added :time', ['time' => $passkey['created_at_diff']]) }}
                                    @if ($passkey['last_used_at_diff'])
                                        <span class="mx-1 opacity-50">/</span>
                                        {{ __('Last used :time', ['time' => $passkey['last_used_at_diff']]) }}
                                    @endif
                                </p>
                            </div>
                        </div>

                        <flux:button
                            variant="ghost"
                            size="sm"
                            icon="trash"
                            :aria-label="__('Remove passkey')"
                            wire:click="confirmDelete({{ $passkey['id'] }})"
                            class="text-red-500 hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-950/50"
                        />
                    </div>
                @empty
                    <div class="p-8 text-center">
                        <div class="mx-auto mb-4 flex size-14 items-center justify-center rounded-2xl bg-zinc-100 dark:bg-zinc-800">
                            <flux:icon.key class="size-7 text-zinc-400 dark:text-zinc-500" />
                        </div>
                        <p class="font-medium">{{ __('No passkeys yet') }}</p>
                        <flux:text class="mt-1">{{ __('Add a passkey to sign in without a password') }}</flux:text>
                    </div>
                @endforelse
            </div>

            <x-passkey-registration />
        </div>
    </x-settings.layout>

    <flux:modal name="delete-passkey-modal" class="max-w-md md:min-w-md" @close="closeDeleteModal" wire:model="showDeleteModal">
        <div class="space-y-6">
            <div class="space-y-2">
                <flux:heading size="lg">{{ __('Remove passkey') }}</flux:heading>
                <flux:text>
                    {{ __('Are you sure you want to remove the passkey ":name"? You will no longer be able to use it to sign in.', ['name' => $deletingPasskeyName]) }}
                </flux:text>
            </div>

            <div class="flex justify-end gap-3">
                <flux:button variant="outline" wire:click="closeDeleteModal">{{ __('Cancel') }}</flux:button>
                <flux:button variant="danger" wire:click="deletePasskey">{{ __('Remove passkey') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</section>
