import { Passkeys } from '@laravel/passkeys';

// Exposed globally for the Alpine components (passkey-verify, passkey-registration), which can't import.
window.Passkeys = Passkeys;
window.dispatchEvent(new CustomEvent('passkeys:ready'));
