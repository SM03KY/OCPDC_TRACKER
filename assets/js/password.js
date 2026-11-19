// Password-policy feedback for the browser.
//
// The server is the authority: `validate_password_policy()` in ledger_store.php refuses a new
// password that is too short, that is missing a character class, or that is the username. This
// mirrors those rules so the checklist a person reads while typing cannot disagree with the
// answer the server would give. The length is counted in UTF-8 bytes rather than JavaScript
// UTF-16 code units because PHP measures it with `strlen()`, which is bytes.
//
// Dependency-free, so `node --test` can exercise it without a browser.

/** The shortest password the server accepts, in UTF-8 bytes. */
export const PASSWORD_MIN_LENGTH = 12;

/** The UTF-8 byte length of a value, matching PHP's `strlen()` on the same string. */
export function utf8ByteLength(value) {
    return new TextEncoder().encode(String(value ?? "")).length;
}

/**
 * Every requirement of the password policy, in the order it is shown, each marked met or not.
 *
 * `key` is stable so a renderer can find a row again; `label` is the words a person reads.
 */
export function passwordPolicyChecks(password, username = "") {
    const value = String(password ?? "");
    return [
        { key: "length", label: "At least " + PASSWORD_MIN_LENGTH + " characters", met: utf8ByteLength(value) >= PASSWORD_MIN_LENGTH },
        { key: "upper", label: "An upper case letter", met: /[A-Z]/.test(value) },
        { key: "lower", label: "A lower case letter", met: /[a-z]/.test(value) },
        { key: "number", label: "A number", met: /\d/.test(value) },
        { key: "symbol", label: "A symbol", met: /[^A-Za-z0-9]/.test(value) },
        { key: "username", label: "Not the same as your username", met: value.toLowerCase() !== String(username ?? "").toLowerCase() }
    ];
}
