# PHPStan Custom Rules for OpenEMR

This directory contains custom PHPStan rules to enforce modern coding patterns in OpenEMR.

## Rules

### ForbiddenGlobalsAccessRule

**Purpose:** Prevents direct `$GLOBALS` array access in favor of `OEGlobalsBag::getInstance()`.

**What it catches:**
- `$GLOBALS['key']` - Direct array access (single or double quotes)
- `$GLOBALS["key"]` - Direct array access with double quotes
- `$value = $GLOBALS['setting']` - Variable assignment from $GLOBALS
- `function($GLOBALS['param'])` - Passing $GLOBALS values as parameters

**What it doesn't catch (intentionally):**
- `global $GLOBALS;` - Global declarations (rare edge case, can be addressed separately if needed)
- References to `$GLOBALS` in comments or strings

**Rationale:**
- **Testability** - `OEGlobalsBag` can be mocked in unit tests
- **Type safety** - Proper return types instead of mixed
- **Dependency injection** - Can be injected into constructors
- **Consistency** - Centralized access pattern for globals
- **Gradual deprecation** - Path to eventually removing `$GLOBALS` superglobal dependency

**Before (❌ Forbidden):**
```php
$value = $GLOBALS['some_setting'];
```

**After (✅ Recommended):**
```php
use OpenEMR\Core\OEGlobalsBag;

$globals = OEGlobalsBag::getInstance();
$value = $globals->get('some_setting');

// Note: For encrypted values, you still need CryptoGen:
use OpenEMR\Common\Crypto\CryptoGen;

$cryptoGen = new CryptoGen();
$apiKey = $cryptoGen->decryptStandard($globals->get('gateway_api_key'));
```

### ForbiddenFunctionsRule

**Purpose:** Prevents use of legacy functions:
- Legacy `sql.inc.php` functions in the `src/` directory
- `call_user_func()` and `call_user_func_array()` functions (use modern PHP syntax instead)
- `error_log()` function (use `Psr\Log\LoggerInterface` instead, through OpenEMR\BC\ServiceContainer::getLogger() if needed)
- `preg_match()`, `preg_match_all()`, `preg_replace()`, `preg_replace_callback()`, `preg_replace_callback_array()`, `preg_split()` and `preg_grep()` (use `Composer\Pcre\Preg` instead)
- `filter_input()`, `filter_input_array()` and `filter_has_var()` (read the Symfony `Request` input bags instead)
- `base64_decode()` (use `ParagonIE\ConstantTime\Base64::decode()` instead)

**Rationale for SQL functions:** Contributors should use `QueryUtils` or `DatabaseQueryTrait` instead for modern database patterns.

**Rationale for call_user_func:**
- Modern PHP supports **uniform variable syntax** for dynamic function calls
- The **argument unpacking operator** (`...`) provides cleaner syntax
- Variadic functions with `...$args` are more readable than array-based arguments
- Better static analysis and IDE support with modern syntax

**Before (❌ Forbidden):**
```php
// Legacy dynamic function calls
$result = call_user_func('myFunction', $arg1, $arg2);
$result = call_user_func_array('myFunction', [$arg1, $arg2]);
$result = call_user_func([$object, 'method'], $arg1);
$result = call_user_func_array([$object, 'method'], $args);
```

**After (✅ Recommended):**
```php
// Modern PHP 7+ syntax
$result = myFunction($arg1, $arg2);

// Dynamic function name
$functionName = 'myFunction';
$result = $functionName($arg1, $arg2);

// With argument unpacking
$args = [$arg1, $arg2];
$result = $functionName(...$args);

// Object method calls
$result = $object->method($arg1);
// or with callable syntax
$callable = [$object, 'method'];
$result = $callable($arg1, $arg2);
// or with argument unpacking
$result = $callable(...$args);
```

**Rationale for error_log:**
- **Structured logging** - Use PSR-3 log levels and context arrays
- **Centralized configuration** - Log destinations and formats can be configured globally
- **Testability** - `LoggerInterface` can be mocked in unit tests
- **Consistency** - Uniform logging pattern across the codebase

**Before (❌ Forbidden):**
```php
error_log("Something went wrong: " . $error);
error_log("User {$userId} logged in");
```

**After (✅ Recommended):**
```php
use OpenEMR\BC\ServiceContainer();

$logger = ServiceContainer::getLogger();
$logger->error("Something went wrong", ['error' => $error]);
$logger->info("User logged in", ['userId' => $userId]);
```

**Rationale for preg_* functions:** They report a failed match or a bad pattern by returning `false` or `null`, which a caller can miss and pass on as `''` or `0`. `Composer\Pcre\Preg` has the same methods, throws `Composer\Pcre\PcreException` instead, and returns only the success type. `preg_quote()` cannot fail and stays allowed.

**Before (❌ Forbidden):**
```php
$names = preg_split('/\s+/', $given, 2);
if ($names !== false && isset($names[1])) {
```

**After (✅ Recommended):**
```php
use Composer\Pcre\Preg;

$names = Preg::split('/\s+/', $given, 2);
if (isset($names[1])) {
```

`Preg::isMatch()` returns a `bool`, which reads better in a condition than `Preg::match() === 1`. `Preg::match()` always sets `PREG_UNMATCHED_AS_NULL`, so a group that did not take part in the match is `null`, not `''`.

Some calls need more than a rename, because `Preg` rejects arguments that change the shape of the result. It throws `InvalidArgumentException` for these:

- **`PREG_SET_ORDER`** in `matchAll()`: not supported. Restructure the loop to read the default pattern-ordered groups, for example `$matches[1][$i]` instead of `$matches[$i][1]`.
- **`PREG_OFFSET_CAPTURE`** in a match: call `matchWithOffsets()` or `matchAllWithOffsets()` instead, and `splitWithOffsets()` for `PREG_SPLIT_OFFSET_CAPTURE`. `replaceCallback()` and `replaceCallbackArray()` accept the flag, so keep it there.
- **An array `$subject`** in `replace()`, `replaceCallback()` or `replaceCallbackArray()`: pass one string at a time in a `foreach`. Each call resets `$count`, so if the caller uses it, add up the count from every iteration.

**Rationale for filter_input():** It reports a rejected value as `false` and a missing one as `null`, and the `FILTER_NULL_ON_FAILURE` flag swaps the two, so `??` lets `false` through as a value. It also reads the raw request, so it misses the `$_SERVER` values the front controller rewrites. The `Request` input bags return the declared type. "Request Input" in `AGENTS.md` maps each superglobal to its bag. The rule leaves `filter_var()` alone, because it validates a value the code already holds.

**Before (❌ Forbidden):**
```php
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if ($id === false || $id === null) {
```

**After (✅ Recommended):**
```php
use OpenEMR\Common\Http\CurrentRequest;

$id = CurrentRequest::get()->query->getInt('id');
if ($id === 0) {
```

`getInt()` and `getString()` throw `BadRequestException` when the client sends an array, and `getInt()` also throws for a value that is not an integer. For a string field that may arrive as an array, `OpenEMR\Common\Http\InputString::of()` returns `null` instead.

**Rationale for base64_decode:** In strict mode it returns `false` on bad input, which a caller can miss and pass on as `''`. Without strict mode it never fails: it drops every byte outside the base64 alphabet, decodes through misplaced padding, and turns bad input into wrong bytes. `ParagonIE\ConstantTime\Base64::decode($s, true)` returns a `string` and throws `RangeException` instead. `base64_encode()` cannot fail and stays allowed. Error identifier: `openemr.forbiddenBase64Decode`.

**Before (❌ Forbidden):**
```php
$raw = base64_decode($value, true);
if ($raw === false) {
    return null;
}
```

**After (✅ Recommended):**
```php
use ParagonIE\ConstantTime\Base64;

try {
    $raw = Base64::decode($value, true);
} catch (\RangeException) {
    return null;
}
```

`Base64::decode($s, true)` also rejects two inputs that strict `base64_decode()` accepts: whitespace anywhere in the input, and non-zero bits after the last full byte (`YR==`). If the input can carry line breaks, such as MIME or PEM text, remove them on purpose before decoding. `StrictBase64DecodeToConstantTimeRector` converts the strict calls whose `false` handling carries over, and skips the rest.

`OpenEMR\Common\Utils\LenientBase64::decode()` keeps the non-strict behavior for calls whose input has not been checked yet. Don't add new callers; move existing ones to `Base64::decode($s, true)` once their input is known to be canonical.

### ForbiddenClassesRule

**Purpose:** Prevents use of `laminas-db` classes outside of the `zend_modules` directory.

**Rationale:** Laminas-DB is deprecated and scheduled for removal.

### ForbiddenCoversRule

**Purpose:** Prevents use of `@covers` docblock annotations and `#[CoversClass]`/`#[CoversFunction]` PHP attributes in test files.

**Rationale:** These annotations restrict PHPUnit's coverage attribution to only the listed symbols, which causes transitively used code to be excluded from coverage reports. This results in test file lines showing 0% in codecov patch coverage reports on test-only PRs.

**Before (❌ Forbidden):**
```php
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @covers \OpenEMR\Services\SomeService
 */
#[CoversClass(SomeService::class)]
class SomeServiceTest extends TestCase
{
    /**
     * @covers \OpenEMR\Services\SomeService::someMethod
     */
    public function testSomeMethod(): void
    {
        // test code
    }
}
```

**After (✅ Recommended):**
```php
class SomeServiceTest extends TestCase
{
    public function testSomeMethod(): void
    {
        // test code - coverage is tracked automatically for all exercised code
    }
}
```

### Disallowed empty() (via phpstan-strict-rules)

**Purpose:** Prevents use of the `empty()` language construct.

**What it catches:**
- `if (empty($var))` - Empty check on any variable
- `empty($array['key'])` - Empty check on array access
- `!empty($value)` - Negated empty checks

**Rationale:**
- **Surprising behavior** - `empty("0")` returns `true` (string "0" is considered empty)
- **Silent failures** - `empty()` on undefined variables returns `true` without warning
- **Type confusion** - `empty(0)`, `empty(0.0)`, `empty([])`, `empty(null)`, `empty(false)`, and `empty("")` all return `true`

**Before (❌ Forbidden):**
```php
if (empty($value)) {
    // What are we actually checking for?
}
```

**After (✅ Recommended):**
```php
// Be explicit about what you're checking
if ($value === null) {              // Check for null
if ($value === '') {                // Check for empty string
if ($value === null || $value === '') {  // Check for null or empty string
if (count($array) === 0) {          // Check for empty array
if (!$array) {                      // Boolean check on array (empty array is falsy)

// For checking if a variable or key exists
if (isset($var)) {                  // Check if variable is set and not null
if (isset($array['key'])) {         // Check if array key exists and is not null
if (array_key_exists('key', $array)) {  // Check if array key exists (even if null)
```

**Configuration:** This rule is provided by `phpstan/phpstan-strict-rules`, which is enabled rule by rule:

```yaml
parameters:
  strictRules:
    allRules: false
    disallowedEmpty: true
    noVariableVariables: true
```

### No variable method, property or variable names (via phpstan-strict-rules)

**Purpose:** Requires every method call, property access and variable to be named in the source, so PHPStan can check that its target exists.

**What it catches:**
- `$object->$method()` and `$class::$method()`
- `$object->$method(...)` and `$class::$method(...)` (first-class callables)
- `$object->$property` and `$class::$$property`
- `$$name` (variable variables)

**Rationale:** PHPStan checks that `$prescription->fragment_action()` exists, but it cannot resolve `$controller->$method()`, and a search for the method name doesn't find the caller either. #16531 removed `C_Prescription::fragment_action()` as having no callers. `Controller::dispatch()` still reached it by building the name `"{$action}_action"` from `'action' => 'fragment'`, so static analysis passed, and the patient dashboard's Prescriptions card failed on master with `Action 'fragment' does not exist on controller: C_Prescription`. #16598 fixes the card.

**Before (❌ Forbidden):**
```php
$method = "{$action}_action";
return $controller->$method();
```

**After (✅ Recommended):**
```php
// Name each target, so removing one is an analysis error
return match ($action) {
    'list' => $controller->list_action(),
    'edit' => $controller->edit_action(),
};
```

**Baseline:** existing occurrences are in `.phpstan/baseline/method.dynamicName.php`, `staticMethod.dynamicName.php`, `property.dynamicName.php` and `variable.dynamicName.php`, so the rule fails new code only (a variable static property, `staticProperty.dynamicName`, has none). A count can go down, never up. `Controller::dispatch()` is among them; replacing its string routing with named actions removes those entries.

### ForbiddenCurlFunctionsRule

**Purpose:** Prevents use of raw `curl_*` functions throughout the codebase.

**What it catches:**
- `curl_init()` - Initialize a cURL session
- `curl_setopt()` - Set an option for a cURL transfer
- `curl_exec()` - Execute a cURL session
- `curl_close()` - Close a cURL session
- Any other `curl_*` function calls

**Rationale:**
- **Testability** - GuzzleHttp can be easily mocked in unit tests
- **PSR-7 Compliance** - Standard HTTP message interfaces
- **Error Handling** - Better exception handling and error messages
- **Maintainability** - Consistent HTTP client usage across the codebase
- **Features** - Built-in middleware, authentication, retries, and more

**Before (❌ Forbidden):**
```php
$ch = curl_init('https://api.example.com/data');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bearer token']);
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($httpCode !== 200) {
    // handle error
}

$data = json_decode($response, true);
```

**After (✅ Recommended):**
```php
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

try {
    $client = new Client();
    $response = $client->request('GET', 'https://api.example.com/data', [
        'headers' => [
            'Authorization' => 'Bearer token'
        ]
    ]);

    $data = json_decode($response->getBody()->getContents(), true);
} catch (GuzzleException $e) {
    // handle error with proper exception
    $this->logger->error('API request failed', ['exception' => $e]);
}
```

**Or using OpenEMR's oeHttp wrapper:**
```php
use OpenEMR\Common\Http\oeHttp;

$response = oeHttp::get('https://api.example.com/data', [
    'headers' => [
        'Authorization' => 'Bearer token'
    ]
]);

$data = json_decode($response->getBody()->getContents(), true);
```

### ForbiddenDirectOutputRule

**Purpose:** Prevents PHP from writing to the output stream itself. PHP files hold classes; rendering for the browser goes through a Symfony `Response` or a Twig template.

**What it catches** (everywhere except the top-level `tests/` directory):
- Inline HTML outside a PHP block, one error per non-blank line
- `echo`, including `<?= ?>`
- `print`
- `printf()`, `vprintf()`, `readfile()`, `fpassthru()`
- `header()` and `http_response_code()`: set headers and the status on the `Response` instead

The rule reads the whole file, so output after an `exit` or `return`, which PHPStan otherwise skips as unreachable, still counts.

**What it doesn't catch (yet):**
- HTML built in a string and returned to a caller that already echoes it
- Swaps within one file: removing one `echo` and adding another keeps the file's count, so the baseline still matches
- Other ways to write output, such as `exit('message')`, `print_r()`, `var_dump()`, and writes to `php://output`

**Baseline:** existing occurrences are in `.phpstan/baseline/openemr.forbiddenDirectOutput.php`, counted per file and per construct. A count can go down, never up: moving markup into Twig lowers it, and `reportUnmatchedIgnoredErrors` then requires the lower count to be committed.

**Before (❌ Forbidden):**
```php
<?php
$rows = $service->getRows();
?>
<table>
<?php foreach ($rows as $row) { ?>
    <tr><td><?php echo text($row['name']); ?></td></tr>
<?php } ?>
</table>
```

**After (✅ Recommended):**
```php
use OpenEMR\Common\Twig\TwigContainer;
use Symfony\Component\HttpFoundation\Response;

$twig = (new TwigContainer(null, $kernel))->getTwig();

return new Response($twig->render('example/rows.html.twig', [
    'rows' => $service->getRows(),
]));
```

```twig
<table>
{% for row in rows %}
    <tr><td>{{ row.name|text }}</td></tr>
{% endfor %}
</table>
```

Serve files with `BinaryFileResponse` or `StreamedResponse` instead of `readfile()` or `fpassthru()`. Console commands write to the Symfony Console `OutputInterface`.

### HandBuiltQueryStringRule and HandBuiltQueryStringTemplateRule

**Purpose:** Prevents joining URL query parameters by hand. `OpenEMR\Common\Http\QueryString` encodes every key and value, so none can be forgotten.

**What they catch:**
- A literal ending in `?key=`, `&key=` or `&amp;key=` joined to a value, by concatenation or interpolation
- `key=` on its own between a runtime value and another value, because the first may be a URL: `$url . 'document_id=' . $id`
- A key that is itself a runtime value: `'&' . $name . '=' . $value`
- In templates, the same patterns made of inline HTML and `echo`, including JavaScript that joins an echoed value: `'x.php?id=' + <?php echo js_url($id); ?>`

**What they don't catch:** URLs joined entirely in JavaScript, URLs in Twig or Smarty templates, and `sprintf()` formats such as `'x.php?id=%s'`.

**Not every finding should be converted:** the rules match text, so they also flag strings that only look like URLs. A SMART scope (`patient/Observation.rs?category=...`), a FHIR conditional reference (`Patient?identifier=system|value`), and a stored FHIR resource path are compared literally, and encoding them breaks the match. Leave those as they are.

**Baseline:** existing occurrences are in `.phpstan/baseline/openemr.handBuiltQueryString.php`, counted per file and per key.

**Before (❌ Forbidden):**
```php
$url = 'summary.php?set_pid=' . urlencode($pid) . '&mode=' . urlencode($mode);
```

**After (✅ Recommended):**
```php
use OpenEMR\Common\Http\QueryString;

$url = 'summary.php?' . QueryString::build(['set_pid' => $pid, 'mode' => $mode]);
$url = QueryString::append($url, ['page' => $page]); // Adds '?' or '&' as needed
```

The result is URL-encoded only. Escape it where it is printed, with `attr()` or `js_escape()`. For values PHPStan cannot type yet, such as database rows, use `buildUntyped()` or `appendUntyped()`.

### RequireStrictTypesRule

**Purpose:** Requires every PHP file to start with `declare(strict_types=1)`, as `AGENTS.md` asks of new files.

**What it catches:** a file whose first statement is not `declare(strict_types=1)`, including `declare(strict_types=0)` and a `declare` of something else. A shebang line before `<?php` is allowed.

**Baseline:** the files that predate the rule are in `.phpstan/baseline/openemr.strictTypesMissing.php`, so the rule fails new files only. Do not add the declaration to a listed file as part of an unrelated change. It changes how every call in that file coerces scalars, so a value PHP used to convert now throws a `TypeError`. So add the declaration to listed files in a change of its own, with the burn-down tooling:

1. `composer strict-types-candidates -- <paths>` lists the files that can take the declaration safely. It runs `SafeDeclareStrictTypesRector` (in `tests/Rector/Rules/`) through `rector-strict-types.php`, which accepts a file only when the native type of every call and attribute argument, return value and typed-property assignment already matches its declared type. It skips files with inline HTML, counts a call it cannot resolve as unsafe, and leaves out the frozen `interface/`, `library/` and `portal/` directories.
2. `composer strict-types-apply -- <paths>` adds the declaration below the file header of those files.
3. `composer phpstan-baseline` removes their `openemr.strictTypesMissing` entries. It regenerates the whole baseline, so check what it wrote: `git diff --numstat .phpstan/baseline/` must list only `openemr.strictTypesMissing.php`, with no added lines. Any other change means the batch or its base added a PHPStan error. Find it and fix it, or drop the file that caused it from the batch, rather than committing the new entry. The PHPStan Baseline Diff comment on the PR compares only totals per identifier, so a removed entry and an added one under the same identifier cancel out there; it does not replace this check.

PHPStan's type errors are not a substitute for step 1. While the declaration is missing, PHPStan accepts a `Stringable` object for a `string` parameter, which strict mode rejects, and many `argument.type`, `return.type` and `assign.propertyType` entries are PHPDoc-only mismatches that strict mode never sees. A file the rule skips needs its coercions fixed before it can take the declaration.

## Baseline

Existing violations are recorded in `.phpstan/baseline/` as individual PHP files, organized by error type. The `loader.php` file includes all baseline files. New code should follow the patterns documented above.

To regenerate the baseline after fixing violations:

```bash
composer phpstan-baseline
```

Editing these files by hand makes CI much more likely to fail: the PHPStan check fails when they differ from what this command generates, and a syntax error in any of them stops PHPStan from starting. The command also records any new errors, so check that the diff adds none.

To wipe and rebuild the baseline from scratch (ignoring whatever is currently on disk):

```bash
composer phpstan-baseline-reset
```

This deletes every file under `.phpstan/baseline/`, writes a minimal empty `loader.php`, and then runs `composer phpstan-baseline` to rebuild the per-identifier files from the current codebase. Use this instead of `composer phpstan-baseline` when you want a clean regeneration — for example, when the baseline has drifted, or when the existing files are in a state PHPStan can't even load (leftover merge conflict markers, a truncated file, etc.).

### Fatal-category caps

Certain baseline files hold errors for code that cannot run at load or call time. `.phpstan/fatal-baseline-caps.php` records the current count per file and `tests/Tests/Isolated/PHPStan/FatalBaselineCapsIsolatedTest.php` asserts the actual count equals the cap. Two modes:

- **Whole-file (`all`)** — every baseline entry counts. Used for identifiers where each entry is a symbol that simply doesn't exist:
  - `class.notFound`, `method.notFound`, `staticMethod.notFound`, `trait.notFound`, `interface.notFound`
  - `function.notFound`
  - `classConstant.notFound`, `constant.notFound`
  - `include.fileNotFound`, `includeOnce.fileNotFound`, `requireOnce.fileNotFound`, `require.fileNotFound`
  - `return.missing`, `variable.undefined`

- **Confident non-object (`confidentNonObject`)** — only entries whose reported type narrows to a definitely-non-object (e.g. `on bool`, `on null`, `on array`) count. PHPStan also fires `*.nonObject` on `mixed` and class-union types like `SomeClass|null`; those aren't certain crashes and are excluded. Covered identifiers:
  - `method.nonObject`, `staticMethod.nonObject`
  - `property.nonObject`, `classConstant.nonObject`
  - `clone.nonObject`

If you regenerate the baseline and a count changes:

- **Count went down** — lower the cap in `fatal-baseline-caps.php` to match.
- **Count went up** — fix the underlying code instead of raising the cap. Each entry resolves to one of four fixes: delete dead code, wrap optional code in `class_exists()` / `function_exists()` / `defined()`, add a PHPStan stub, or install the missing dependency.

See openemr/openemr#11792 for the plan to drive every cap to zero.

## Running PHPStan

```bash
composer phpstan
```
