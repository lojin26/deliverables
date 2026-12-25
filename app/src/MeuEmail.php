<?php
/**
 * The university email rule (FR-35), in one place.
 *
 * The policy is written `@*.meu.edu.jo` in prose. That notation describes a POLICY: the exact
 * base domain, plus every syntactically valid subdomain beneath it, to any depth. A literal
 * asterisk is invalid input, not a wildcard a user may type.
 *
 * This class is the single authority. `Auth::emailDomainAllowed()` delegates to it, the
 * registration controller delegates to it, and any future path that lets somebody change their
 * university address must delegate to it too. Client-side JavaScript mirrors the message only —
 * it is never the check, and the form works with JavaScript disabled.
 *
 * Why a class and not a loose function: the rule has four separable parts (control characters,
 * address syntax, hostname syntax, suffix match) and each needs its own test. Splitting them
 * into named static methods lets `tests/test_email_policy.php` assert each part independently
 * and makes a failure report which part rejected an address.
 */
declare(strict_types=1);

final class MeuEmail
{
    /**
     * The longest address the application can STORE.
     *
     * `users.Email` is `VARCHAR(150)`. RFC limits would allow a good deal more — 64 for the
     * local part plus 253 for the domain — and the validator used to accept up to that, which
     * meant a 160-character address passed every check and then failed at the INSERT with
     * SQLSTATE[22001] on MySQL, or stored over-long on SQLite where TEXT has no bound. Two
     * engines, two different wrong behaviours, and the person registering saw a crash rather
     * than a message.
     *
     * So the bound lives here, beside the other limits, and the address is refused with the
     * ordinary message. **If the column is ever widened, change this constant with it** — they
     * are one decision expressed in two places, and `test_email_policy` group 3 asserts they
     * agree by registering an address of exactly this length and reading it back.
     */
    public const MAX_LENGTH = 150;

    /**
     * The one configured root. Everything else is derived from it, so a deployment that changes
     * the university domain changes this one value (through MEU_EMAIL_DOMAINS) and nothing else.
     */
    public static function root(): string
    {
        $roots = allowed_email_domains();
        $first = $roots[0] ?? 'meu.edu.jo';
        return strtolower(trim($first));
    }

    /**
     * Is this a university address we accept for registration?
     *
     * Accepting an address says NOTHING about who owns it or what it may do. Ownership is
     * proved by the verification link; permissions come from the server's own default. Those
     * are deliberately three separate questions (see §5 of the brief).
     */
    public static function isValid(string $raw): bool
    {
        return self::reason($raw) === '';
    }

    /**
     * Why an address was refused, as a machine-readable reason, or '' when it is accepted.
     *
     * The reasons exist for tests and for logging, not for the user: the user is shown ONE
     * message whatever the cause, because telling an attacker which part of their input failed
     * is a free oracle and telling an honest user "label too long" helps nobody.
     *
     * @return string '' | 'empty' | 'control_chars' | 'too_long' | 'syntax' | 'domain_syntax' | 'not_meu'
     */
    public static function reason(string $raw): string
    {
        // 1. Control characters are rejected BEFORE trimming.
        //
        //    Order matters here and is the subject of fixtures 30 and 31. Trimming first would
        //    silently swallow a trailing "\r\n" — exactly the sequence that turns a stored
        //    address into a header-injection payload later — and the address would then pass.
        //    So: reject anything with a C0/C1 control character or a DEL anywhere, then trim
        //    only ORDINARY spaces, which fixture 10 requires us to tolerate.
        //    The two expressions this used to run inline now live in has_control_chars(), in
        //    helpers.php, because the display-name check needs exactly the same rule for
        //    exactly the same reason. Same behaviour, one implementation.
        if (has_control_chars($raw)) {
            return 'control_chars';
        }

        $email = trim($raw, " ");          // ordinary spaces only — not \t, \n, \r, \0, \x0B
        if ($email === '') {
            return 'empty';
        }
        // Checked on the TRIMMED value, because the surrounding spaces are not stored.
        if (strlen($email) > self::MAX_LENGTH) {
            return 'too_long';
        }

        // 2. Exactly one @, and nothing resembling a list.
        //
        //    FILTER_VALIDATE_EMAIL already refuses most of these, but it is a large and
        //    historically surprising routine; checking the cheap structural facts first means a
        //    change in PHP's filter behaviour cannot quietly widen the rule. Fixtures 25, 27 and
        //    34 live here.
        if (substr_count($email, '@') !== 1) {
            return 'syntax';
        }
        if (strpbrk($email, ",;") !== false) {
            return 'syntax';
        }
        // Embedded whitespace of any kind (fixtures 28, 29). The trim above removed only the
        // outer ordinary spaces, so anything left is inside the address.
        if (preg_match('/\s/u', $email) === 1) {
            return 'syntax';
        }

        // 3. PHP's own address syntax check.
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'syntax';
        }

        [$local, $domain] = explode('@', $email, 2);
        if ($local === '' || $domain === '') {
            return 'syntax';
        }

        // 4. The domain must be a valid ASCII hostname.
        if (!self::isHostname($domain)) {
            return 'domain_syntax';
        }

        // 5. The suffix rule, on the lowercased domain only.
        //
        //    The LOCAL part keeps its case and its plus tag: `person+test@lab.meu.edu.jo` is
        //    accepted as written and stored as the app already stores addresses. Stripping a
        //    plus tag or rewriting a subdomain to the base domain would merge two distinct
        //    people into one account, which §4 forbids outright.
        $d = strtolower($domain);
        $root = self::root();

        // Never a loose `str_contains`: that would accept `meu.edu.jo.example.org` (fixture 15)
        // and `notmeu.edu.jo` (13). The leading dot in the suffix is what makes `my-meu.edu.jo`
        // (14) fail — it is a different domain that merely ends in the same letters.
        return ($d === $root || self::endsWith($d, '.' . $root)) ? '' : 'not_meu';
    }

    /**
     * A syntactically valid ASCII hostname: 1–63 characters a label, alphanumeric at both ends,
     * hyphens allowed inside, 253 characters in total, no empty label and no trailing dot.
     *
     * PHP's FILTER_VALIDATE_EMAIL is more permissive than this about domains in some versions,
     * so this is checked separately rather than relied upon. Fixtures 17–24 and 33 are here.
     */
    public static function isHostname(string $domain): bool
    {
        if ($domain === '' || strlen($domain) > 253) {
            return false;
        }
        // ASCII only. A full-width full stop (fixture 33) looks like a dot and is not one; an
        // IDN address would need punycode conversion before it reached this check.
        if (preg_match('/[^\x21-\x7E]/', $domain) === 1) {
            return false;
        }
        if (str_starts_with($domain, '.') || self::endsWith($domain, '.')) {
            return false;        // empty first label (17) / trailing dot (19)
        }
        if (str_contains($domain, '..')) {
            return false;        // empty middle label (18)
        }
        if (!str_contains($domain, '.')) {
            return false;        // a bare label is never a university address
        }

        foreach (explode('.', $domain) as $label) {
            $len = strlen($label);
            if ($len === 0 || $len > 63) {
                return false;    // 63 is accepted (11), 64 is not (24)
            }
            // Alphanumeric at both ends, [a-z0-9-] inside. This rejects a leading or trailing
            // hyphen (20, 21), an underscore (22) and a literal asterisk (23) in one rule.
            if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?$/', $label) !== 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * The address as the application should store it.
     *
     * Lowercased whole, which is what `users.Email` has always held and what its UNIQUE index
     * is built on. The local part is lowercased too — that is the app's pre-existing behaviour
     * and changing it now would let `Person@meu.edu.jo` register alongside an existing
     * `person@meu.edu.jo`, defeating the constraint.
     *
     * What this does NOT do: strip a plus tag, or rewrite a subdomain to the base domain.
     * Both would merge distinct accounts.
     */
    public static function normalize(string $raw): string
    {
        return strtolower(trim($raw, " "));
    }

    /** str_ends_with() for PHP < 8.0; this project runs 8.3, so it is simply the built-in. */
    private static function endsWith(string $haystack, string $needle): bool
    {
        return function_exists('str_ends_with')
            ? str_ends_with($haystack, $needle)
            : (substr($haystack, -strlen($needle)) === $needle);
    }
}
