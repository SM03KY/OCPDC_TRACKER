// Node tests for the password-policy mirror the change-password dialog shows while typing.
//
// The point of these is that the browser never tells a person a password is acceptable that the
// server would refuse, so the rules are pinned to the ones in `validate_password_policy()` in
// ledger_store.php: 12+ characters, an upper case letter, a lower case letter, a number, a
// symbol, and not the username.
import test from "node:test";
import assert from "node:assert/strict";

import { PASSWORD_MIN_LENGTH, passwordPolicyChecks, utf8ByteLength } from "../../assets/js/password.js";

const met = (checks, key) => checks.find(check => check.key === key).met;
const allMet = checks => checks.every(check => check.met);

test("the checklist names every requirement in a stable order", () => {
    assert.deepEqual(passwordPolicyChecks("", "jdoe").map(check => check.key),
        ["length", "upper", "lower", "number", "symbol", "username"]);
    assert.equal(PASSWORD_MIN_LENGTH, 12, "the server refuses anything shorter than 12 characters");
});

test("an empty password meets nothing it could fail", () => {
    const checks = passwordPolicyChecks("", "jdoe");
    assert.equal(met(checks, "length"), false);
    assert.equal(met(checks, "upper"), false);
    assert.equal(met(checks, "lower"), false);
    assert.equal(met(checks, "number"), false);
    assert.equal(met(checks, "symbol"), false);
    assert.equal(met(checks, "username"), true, "an empty password is not the username");
});

test("a password that satisfies the policy meets every requirement", () => {
    assert.equal(allMet(passwordPolicyChecks("StrongPass1!x", "jdoe")), true);
});

test("each character class is required on its own", () => {
    const cases = [
        ["lowercase1!xx", "upper"],
        ["UPPERCASE1!XX", "lower"],
        ["NoNumberHere!x", "number"],
        ["NoSymbolHere12x", "symbol"]
    ];
    for (const [password, missing] of cases) {
        const checks = passwordPolicyChecks(password, "jdoe");
        assert.equal(met(checks, missing), false, password + " should be missing " + missing);
        assert.equal(checks.filter(check => !check.met).length, 1, password + " should fail only " + missing);
    }
});

test("the length rule is the server's 12-character minimum", () => {
    assert.equal(met(passwordPolicyChecks("Abcdefghi1!x", "jdoe"), "length"), true, "exactly 12 characters is long enough");
    assert.equal(met(passwordPolicyChecks("Abcdefgh1!x", "jdoe"), "length"), false, "11 characters is too short");
});

test("the length rule counts UTF-8 bytes the way PHP's strlen does", () => {
    // Five "é" characters are ten bytes in PHP, not five: the two must agree or the checklist
    // would refuse a password the server accepts.
    const accented = "ééééé";
    assert.equal(utf8ByteLength(accented), 10);
    assert.equal(met(passwordPolicyChecks(accented, "jdoe"), "length"), false);
    assert.equal(met(passwordPolicyChecks(accented + "Ab1!é", "jdoe"), "length"), true);
});

test("a symbol is any character outside A-Z a-z 0-9", () => {
    for (const symbol of ["!", "@", "#", " ", "é", "₱"]) {
        assert.equal(met(passwordPolicyChecks("Passw0rdAbc" + symbol, "jdoe"), "symbol"), true, JSON.stringify(symbol) + " should count as a symbol");
    }
});

test("the password may not be the username, whatever its case", () => {
    assert.equal(met(passwordPolicyChecks("JDOE", "jdoe"), "username"), false);
    assert.equal(met(passwordPolicyChecks("jdoe", "jdoe"), "username"), false);
    assert.equal(met(passwordPolicyChecks("jd0e1!Xabcd", "jdoe"), "username"), true);
});

test("a missing or non-string value is read as empty rather than throwing", () => {
    assert.equal(allMet(passwordPolicyChecks(null, "jdoe")), false);
    assert.equal(met(passwordPolicyChecks(undefined, "jdoe"), "username"), true);
    assert.equal(met(passwordPolicyChecks(12345678, "jdoe"), "number"), true);
});
