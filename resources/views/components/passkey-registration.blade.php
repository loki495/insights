@assets
@vite('resources/js/passkeys.js')
@endassets

<div
    x-data="{
        supported: false,
        showForm: false,
        name: '',
        loading: false,
        error: null,
        needsConfirmation: false,
        updateSupport() {
            this.supported = Boolean(window.Passkeys?.isSupported());
        },
        getDefaultPasskeyName() {
            const ua = navigator.userAgent;

            const browser = [
                { pattern: /Edg|Edge/, name: 'Edge' },
                { pattern: /OPR|Opera|OPiOS/, name: 'Opera' },
                { pattern: /Firefox|FxiOS/, name: 'Firefox' },
                { pattern: /Chrome|CriOS/, name: 'Chrome' },
                { pattern: /Safari/, name: 'Safari' },
            ].find(({ pattern }) => pattern.test(ua))?.name;

            const os = [
                { pattern: /iPhone/, name: 'iPhone' },
                { pattern: /iPad|Macintosh(?=.*Mobile)/, name: 'iPad' },
                { pattern: /Android/, name: 'Android' },
                { pattern: /Mac/, name: 'Mac' },
                { pattern: /Windows/, name: 'Windows' },
                { pattern: /Linux/, name: 'Linux' },
            ].find(({ pattern }) => pattern.test(ua))?.name;

            return [browser, os].filter(Boolean).join(' on ') || '';
        },
        init() {
            this.name = this.getDefaultPasskeyName();
            this.updateSupport();

            window.addEventListener('passkeys:ready', () => this.updateSupport(), { once: true });
        },
        async register() {
            if (!this.name.trim()) return;

            this.loading = true;
            this.error = null;
            this.needsConfirmation = false;

            try {
                await window.Passkeys.register({
                    name: this.name,
                    routes: {
                        options: @js(route('passkey.registration-options')),
                        submit: @js(route('passkey.store')),
                    },
                });
                this.name = this.getDefaultPasskeyName();
                this.showForm = false;
                await $wire.loadPasskeys();
            } catch (e) {
                if (e.constructor?.name === 'UserCancelledError') return;

                // The server answers 423 'Password confirmation required.' once the confirmation has expired.
                if (/confirmation required/i.test(e.message)) {
                    this.needsConfirmation = true;
                    this.error = @js(__('Your password confirmation has expired. Confirm your password again to add a passkey.'));
                } else {
                    this.error = e.message;
                }
            } finally {
                this.loading = false;
            }
        },
        cancel() {
            this.showForm = false;
            this.name = this.getDefaultPasskeyName();
            this.error = null;
            this.needsConfirmation = false;
        },
    }"
>
    <div x-show="!supported" style="display: none">
        <flux:text>{{ __('Passkeys are not supported in this browser.') }}</flux:text>
    </div>

    <div x-show="supported && !showForm" style="display: none">
        <flux:button variant="primary" icon="plus" x-on:click="showForm = true">
            {{ __('Add passkey') }}
        </flux:button>
    </div>

    <div
        x-show="supported && showForm" style="display: none"
        class="space-y-4 rounded-lg border border-zinc-200 bg-zinc-50 p-4 dark:border-zinc-700 dark:bg-zinc-800/50"
    >
        <flux:input
            :label="__('Passkey name')"
            x-model="name"
            :placeholder="__('e.g., MacBook Pro, iPhone')"
            x-on:keydown.enter.prevent="register()"
        />
        <flux:text class="!mt-1">{{ __('Give this passkey a name to help you identify it later.') }}</flux:text>

        <div x-show="error" style="display: none" class="text-sm text-red-600 dark:text-red-400">
            <p x-text="error"></p>
            {{-- A plain link, not wire:navigate: reloading the page runs the password confirmation redirect. --}}
            <a x-show="needsConfirmation" style="display: none" href="{{ route('settings.passkeys') }}" class="underline">
                {{ __('Confirm password') }}
            </a>
        </div>

        <div class="flex gap-2">
            <flux:button variant="primary" x-on:click="register()" x-bind:disabled="loading || !name.trim()">
                <span x-show="!loading">{{ __('Register passkey') }}</span>
                <span x-show="loading" style="display: none">{{ __('Registering...') }}</span>
            </flux:button>
            <flux:button variant="ghost" x-on:click="cancel()">
                {{ __('Cancel') }}
            </flux:button>
        </div>
    </div>
</div>
