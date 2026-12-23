<?php
/** @noinspection PhpLoopCanBeConvertedToArrayFilterInspection - foreach is faster than array_filter with closure */
declare(strict_types=1);
namespace Itools\SmartArray;

use stdClass;
use Throwable, Error, InvalidArgumentException, JsonException, RuntimeException;
use ArrayAccess, ArrayIterator, IteratorAggregate, Iterator, Countable, JsonSerializable, Closure, ReflectionFunction;
use Itools\SmartString\SmartString;

// import built-ins so calls resolve at compile time instead of per-call lookups; NamespacedCallsTest keeps this list exact
use function addcslashes, array_column, array_filter, array_key_exists, array_key_first, array_key_last, array_keys, array_map, array_merge, array_multisort, array_slice, array_unique, array_values, basename, count, debug_backtrace, func_num_args, get_debug_type, header, headers_sent, http_response_code, implode, is_array, is_bool, is_callable, is_finite, is_float, is_int, is_null, is_object, is_scalar, is_string, json_decode, json_encode, max, method_exists, ob_end_clean, preg_match, preg_replace, rtrim, sort, spl_object_id, sprintf, str_contains, str_pad, str_repeat, strlen, trigger_error, trim, var_export;
use const ARRAY_FILTER_USE_BOTH, DEBUG_BACKTRACE_IGNORE_ARGS, E_USER_WARNING, JSON_HEX_AMP, JSON_HEX_APOS, JSON_HEX_QUOT, JSON_HEX_TAG, JSON_INVALID_UTF8_SUBSTITUTE, JSON_THROW_ON_ERROR, JSON_UNESCAPED_SLASHES, SORT_ASC, SORT_DESC, SORT_REGULAR;

/**
 * SmartArrayBase - Base implementation for SmartArray and SmartArrayHtml.
 *
 * Uses wide return types that SmartArray and SmartArrayHtml narrow per mode.
 * Do not instantiate directly - use SmartArray or SmartArrayHtml.
 *
 * Extends stdClass to enable clean IDE property autocomplete. Without this,
 * IDEs show "processed by magic method" warnings on every $row->property access.
 */
abstract class SmartArrayBase extends stdClass implements SmartBase, ArrayAccess, IteratorAggregate, Countable, JsonSerializable
{
    use SharedHelpers;
    use Deprecations;

    //region Internal Storage

    /**
     * Internal array storage
     */
    private array $data = [];

    /**
     * True while every value is a child SmartArray (or the array is empty), so
     * getIterator() can skip SmartString wrapping and iterate the fast way.
     * Storing a scalar or null sets this false. An unset can leave it
     * stale-false, which only means the slower, always-correct wrapping path
     * until the next rows() scan proves every element is a row and sets it
     * true again.
     */
    private bool $rowsOnly = true;

    /**
     * True once any child SmartArray has been stored, so toArray() can hand back
     * internal data as-is (copy-on-write) when there are no children to convert.
     * Never cleared on unset: a stale true only means the slower, always-correct
     * element-by-element rebuild.
     */
    private bool $hasRows = false;

    /**
     * Plain-array snapshot of this collection, kept so toArray() can hand it back
     * without rebuilding. fromDatabaseRows() stores the rows it was given, and
     * transforms (where(), sortBy(), indexBy(), ...) store the plain array they
     * built their result from. Costs almost nothing to keep: the child rows share
     * the same value storage via copy-on-write.
     *
     * Staleness rule: every write clears the written object's snapshot and its
     * root's (see setElement()), and toArray() only serves a snapshot while the
     * root's is still set. Sets derived from a result set share that root, so one
     * write anywhere disables every related snapshot at once - snapshots are never
     * re-set after a write, so from then on reads use the slower, always-correct
     * rebuild.
     *
     * Calling clone() on a built collection is not supported: the clone shares
     * the same row objects, so writes through one clone show through all of them.
     * The internal clones in construction are fine - they all happen before this
     * property is set.
     */
    private ?array $sourceRows = null;

    //endregion
    //region Position Properties

    /**
     * The SmartArray this element was built into, used to compute position metadata.
     * Set during parent construction; null on root arrays.
     */
    private ?SmartArrayBase $parent = null;

    /**
     * 1-based position within $parent, set by the first position() call on any row.
     * 0 = not computed yet (or not a child element).
     */
    private int $position = 0;

    /**
     * Returns true if this element is the first child in its parent SmartArray.
     *
     *     foreach ($rows as $row) {
     *         if ($row->isFirst()) {
     *             echo '<ul>';
     *         }
     *         echo "<li>$row->name</li>";
     *         if ($row->isLast()) {
     *             echo '</ul>';
     *         }
     *     }
     *
     * @return bool
     */
    public function isFirst(): bool
    {
        return $this->position() === 1;
    }

    /**
     * Returns true if this element is the last child in its parent SmartArray.
     *
     * @return bool
     */
    public function isLast(): bool
    {
        return $this->parent !== null && $this->position() === count($this->parent->data);
    }

    /**
     * Returns the 1-based position of this element within its parent SmartArray.
     *
     *     foreach ($rows as $row) {
     *         echo "Row {$row->position()} of " . $rows->count();
     *     }
     *
     * The first call on any row sets the position of every row in the collection, and
     * those positions are kept, so rows added or removed after that don't change them.
     * A row added later gets its position the first time it's asked.
     *
     * @return int 1-based position (0 if not a child element)
     */
    public function position(): int
    {
        // One pass numbers every row, so a loop calling isLast() on each row reads the
        // parent once instead of once per row
        if ($this->position === 0 && $this->parent !== null) {
            $i = 0;
            foreach ($this->parent->data as $sibling) {
                $i++;
                if ($sibling instanceof self && $sibling->position === 0) {
                    $sibling->position = $i;
                }
            }
        }
        return $this->position;
    }

    //endregion
    //region Creation and Conversion

    /**
     * Constructs a new SmartArray from an array, recursively converting nested arrays
     * into child SmartArray instances. Scalar values are stored as-is and wrapped in
     * SmartString on access (when enabled). Sets position metadata on child SmartArrays.
     *
     *     $sa = new SmartArray(['name' => 'Alice', 'age' => 30]);
     *     $sa = new SmartArray($records); // nested arrays become child SmartArrays
     *
     * @param array $array      The input array to convert into a SmartArray.
     * @param array $properties An associative array of internal properties.
     *                          (Legacy boolean arguments are handled by the SmartArray/SmartArrayHtml constructors.)
     *
     * @noinspection UnusedConstructorDependenciesInspection
     */
    public function __construct(array $array = [], array $properties = [])
    {
        // Set internal properties from the known keys (a fixed list is faster than
        // property_exists() per key, and internal storage like $data stays private).
        // Keep the list in sync with fromDatabaseRows(), which assigns it inline to
        // skip this constructor.
        $this->useSmartStrings = $properties['useSmartStrings'] ?? $this->useSmartStrings;
        $this->loadHandler     = $properties['loadHandler']     ?? null;
        $this->mysqli          = $properties['mysqli']          ?? [];
        $this->root            = $properties['root']            ?? $this;
        $this->parent          = $properties['parent']          ?? null;
        $this->position        = $properties['position']        ?? 0;

        // Add elements; child SmartArrays get a parent link for position metadata
        $childTemplate = null;
        foreach ($array as $key => $value) {
            // Fast path: scalars and nulls, the bulk of real data (encoded on access by getElement)
            if (is_scalar($value) || $value === null) {
                $this->data[$key] = $value;
                $this->rowsOnly   = false;
                continue;
            }

            // Nested arrays become child rows. The template child is built once and cloned
            // per row (cheaper than running the constructor), and all-scalar rows - typical
            // database rows - assign their data wholesale: a copy-on-write array assignment
            // instead of a per-field loop.
            if (is_array($value)) {
                if ($childTemplate === null) {
                    $childTemplate         = new static([], $this->getInternalProperties());
                    $childTemplate->parent = $this;
                }

                $allScalar = true;
                foreach ($value as $fieldValue) {
                    if (!is_scalar($fieldValue) && $fieldValue !== null) {
                        $allScalar = false;
                        break;
                    }
                }
                if ($allScalar) {
                    $child           = clone $childTemplate;
                    $child->data     = $value;
                    $child->rowsOnly = $value === [];
                }
                else {
                    $child         = new static($value, $this->getInternalProperties());
                    $child->parent = $this;
                }
                $this->data[$key] = $child;
                $this->hasRows    = true;
                continue;
            }

            // Rare: Smart values unwrap, unsupported types throw
            $this->setElement($key, $value);
            $element = $this->data[$key];
            if ($element instanceof self) {
                $element->parent = $this;
            }
        }
    }

    /**
     * Builds a result set from trusted database rows: a list of flat arrays with
     * scalar or null values, the shape mysqli's fetch_all(MYSQLI_ASSOC) returns.
     * ZenDB calls this for query results; call it yourself only when rows have
     * exactly that shape - nested arrays or objects inside a row are not converted
     * here, use the constructor for those.
     *
     * Skips the per-field type scan the constructor needs on unknown input, and
     * keeps the original rows so toArray() can return them without rebuilding.
     *
     *     $resultSet = SmartArrayHtml::fromDatabaseRows($result->fetch_all(MYSQLI_ASSOC));
     *     $resultSet = SmartArray::fromDatabaseRows($rows, ['loadHandler' => $handler]);
     *
     * @internal ZenDB result-set plumbing; interface may change between releases
     * @param array $rows       List of flat arrays with scalar/null values
     * @param array $properties Internal properties, same keys as the constructor
     */
    public static function fromDatabaseRows(array $rows, array $properties = []): static
    {
        // Rare: an explicit useSmartStrings key goes through the constructor for its validation
        if (isset($properties['useSmartStrings'])) {
            $resultSet = new static([], $properties);
        }
        else {
            // Clone a cached blank instead of running the constructor chain: same fresh-instance
            // state at a fraction of the cost. The blank holds no per-call state - every
            // property fromDatabaseRows accepts is written below, and root must be rebound
            // anyway because the blank's root points at the blank itself.
            // Keep the assignment list in sync with the constructor's.
            static $blanks = [];
            $resultSet = clone ($blanks[static::class] ??= new static());
            $resultSet->loadHandler = $properties['loadHandler'] ?? null;
            $resultSet->mysqli      = $properties['mysqli']      ?? [];
            $resultSet->root        = $properties['root']        ?? $resultSet;
            $resultSet->parent      = $properties['parent']      ?? null;
            $resultSet->position    = $properties['position']    ?? 0;
        }

        if (!$rows) {
            return $resultSet;
        }

        // Same template-clone row building as the constructor, minus the per-field scan.
        // The template is a clone of the still-empty result set: data is empty,
        // loadHandler/mysqli/root/parent carry over to every child, and the template's
        // rowsOnly covers every non-empty row. Position metadata is computed on demand
        // from the parent link, so the loop is just clone, data, store.
        $childTemplate           = clone $resultSet;
        $childTemplate->rowsOnly = false;
        $childTemplate->parent   = $resultSet;
        $childTemplate->position = 0; // the clone carries any caller-passed position; rows must resolve their own
        foreach ($rows as $key => $row) {
            $child       = clone $childTemplate;
            $child->data = $row;
            if ($row === []) {
                $child->rowsOnly = true;
            }
            $resultSet->data[$key] = $child;
        }
        $resultSet->hasRows    = true;
        $resultSet->sourceRows = $rows;
        return $resultSet;
    }

    /**
     * Builds the same result-set graph as fromDatabaseRows() but returns the first
     * row directly: the row ZenDB's selectOne()/queryOne() hand back. root() on the
     * row still returns the full result set. With no rows it returns an empty
     * collection of the called class, so field access fails softly like an empty row.
     *
     *     $row = SmartArrayHtml::fromDatabaseRow($result->fetch_all(MYSQLI_ASSOC));
     *
     * @internal ZenDB result-set plumbing; interface may change between releases
     * @param array $rows       List of flat arrays with scalar/null values
     * @param array $properties Internal properties, same keys as the constructor
     */
    public static function fromDatabaseRow(array $rows, array $properties = []): static
    {
        $resultSet = static::fromDatabaseRows($rows, $properties);

        // No rows: empty collection of the called class with root = the result set,
        // so field access fails softly like an empty row
        if ($rows === []) {
            return clone $resultSet;
        }
        return $resultSet->data[array_key_first($rows)];
    }

    /**
     * Return values as raw PHP types for data processing.
     *
     * Returns the same object if already SmartArray, otherwise creates a new one.
     * Builds a new object and modifies nothing else: the original keeps working
     * unchanged, and root() on the new object still returns the result set it
     * came from, in that result set's original class.
     *
     * @return SmartArray This object if already raw, or a new SmartArray instance
     */
    abstract public function asRaw(): SmartArray;

    /**
     * Return values as HTML-safe SmartString objects.
     *
     * Returns the same object if already SmartArrayHtml, otherwise creates a new one.
     * Builds a new object and modifies nothing else: the original keeps working
     * unchanged, and root() on the new object still returns the result set it
     * came from, in that result set's original class.
     *
     * @return SmartArrayHtml This object if already HTML-safe, or a new SmartArrayHtml instance
     */
    abstract public function asHtml(): SmartArrayHtml;

    //endregion
    //region Value Access

    /**
     * Get first element in array, or SmartNull if array is empty (to allow for further chaining).
     */
    public function first(): static|SmartString|SmartNull|string|int|float|bool|null
    {
        $key = array_key_first($this->data);
        return $key !== null ? $this->getElement($key) : $this->newSmartNull();
    }

    /**
     * Get last element in array, or SmartNull if array is empty (to allow for further chaining).
     */
    public function last(): static|SmartString|SmartNull|string|int|float|bool|null
    {
        $key = array_key_last($this->data);
        return $key !== null ? $this->getElement($key) : $this->newSmartNull();
    }

    /**
     * Get an element by its position in the array, ignoring keys.
     *
     * Uses zero-based indexing (0=first, 1=second) and negative indices (-1=last, -2=second-to-last).
     * Returns SmartNull if out of bounds, or if the index is a missing key (SmartNull) or not a
     * whole number ('abc', '1.9', '1e2') - a bad position in means a missing value out, so chains keep working.
     * Use $array->key for access by key; at() is by position.
     *
     *     $result = DB::query("SELECT MAX(`order`) FROM `uploads`");
     *     $max    = $result->first()->at(0); // Get unaliased column by position
     */
    public function at(int|SmartString|SmartNull $index): static|SmartString|SmartNull|string|int|float|bool|null
    {
        // Unwrap Smart indexes so HTML-mode positions work directly, since every value it
        // hands out is a SmartString. Missing keys (SmartNull) and non-integer values stay
        // missing - is_numeric() would let '1.9' truncate to 1 and '1e2' become 100. The
        // int round-trip accepts only exact integer spellings ('2' but not '02' or '+2').
        if ($index instanceof SmartNull) {
            return $this->newSmartNull();
        }
        if ($index instanceof SmartString) {
            $raw = $index->value();
            if ((string) (int) $raw !== (string) $raw) {
                return $this->newSmartNull();
            }
            $index = (int) $raw;
        }

        $count = count($this->data);
        $index = ($index < 0) ? $count + $index : $index; // Convert negative indexes to positive

        // Bounds-check before array_slice, which clamps out-of-range negative offsets instead of failing
        return match (true) {
            $index < 0 || $index >= $count => $this->newSmartNull(),
            $index === 0                   => $this->first(),
            $index === $count - 1          => $this->last(),
            default                        => $this->getElement(array_key_first(array_slice($this->data, $index, 1, true))),
        };
    }

    /**
     * A write makes kept source rows stale: clears this array's snapshot and its result
     * set's ($this->root is the result set on rows, $this on top-level arrays). Every
     * write path must call this, or toArray() can serve pre-write data (see $sourceRows).
     */
    private function invalidateSourceRows(): void
    {
        $this->sourceRows       = null;
        $this->root->sourceRows = null;
    }

    /**
     * Stores an element with automatic type conversion.
     * Scalars and nulls are stored as-is; arrays are converted to SmartArray instances.
     * Smart values are unwrapped first, so `$a->key = $b->key` works in any mode.
     */
    private function setElement(int|string|null $key, mixed $value): void
    {
        $this->invalidateSourceRows();

        // Unwrap Smart values (SmartString, SmartArray, SmartNull) to their raw
        // equivalents; nested arrays then convert to this array's mode below.
        // The is_object() gate keeps the common scalar case to one cheap check.
        if (is_object($value) && ($value instanceof SmartBase || $value instanceof SmartString)) {
            $value = self::getRawValue($value);
        }

        // Store scalars and nulls as-is (encoded on access by getElement)
        if (is_scalar($value) || is_null($value)) {
            if ($key === null) {
                $this->data[] = $value;
            }
            else {
                $this->data[$key] = $value;
            }
            $this->rowsOnly = false;
            return;
        }

        // Convert nested arrays to SmartArrays (preserving the current class type)
        if (is_array($value)) {
            $value         = new static($value, $this->getInternalProperties());
            $value->parent = $this;
            if ($key === null) {
                $this->data[] = $value;
            }
            else {
                $this->data[$key] = $value;
            }
            $this->hasRows = true;
            return;
        }

        // Throw an exception for unsupported types or anything else
        throw new InvalidArgumentException("SmartArray doesn't support " . get_debug_type($value) . " values. Key $key");
    }

    /**
     * Returns the element at the given key; HTML mode wraps scalars in SmartString.
     * Returns SmartNull if the key doesn't exist; rows inside a result set also warn (see warnIfMissing()).
     */
    private function getElement(int|string $key): static|SmartString|SmartNull|string|int|float|bool|null
    {
        if (array_key_exists($key, $this->data)) {
            $value = $this->data[$key];
            return $this->useSmartStrings && !$value instanceof self
                ? new SmartString($value)
                : $value;
        }

        // Key doesn't exist: warn if this is a result-set row (see warnIfMissing)
        $this->warnIfMissing($key, isOffset: true);

        return $this->newSmartNull();
    }

    /**
     * Converts Smart* objects to their original values while leaving other types unchanged.
     * Recursively unwraps arrays containing Smart* objects.
     *
     *     SmartArrayBase::getRawValue($smartString);  // returns original string
     *     SmartArrayBase::getRawValue($smartArray);   // returns plain array
     *     SmartArrayBase::getRawValue('plain');       // returns 'plain' unchanged
     */
    public static function getRawValue(mixed $value): mixed
    {
        // Checks ordered by measured frequency: plain scalars are the common case
        // (where()/contains() compare values); Smart objects come from setElement()
        if (is_scalar($value) || $value === null) {
            return $value;
        }
        if ($value instanceof SmartString) {
            return $value->value();
        }
        if ($value instanceof self) {
            return $value->toArray();
        }
        if ($value instanceof SmartNull) {
            return null;
        }
        if (is_array($value)) { // for manually passed in arrays
            $raw = [];
            foreach ($value as $key => $element) {
                $raw[$key] = is_scalar($element) || $element === null ? $element : self::getRawValue($element);
            }
            return $raw;
        }
        throw new InvalidArgumentException("Unsupported value type: " . get_debug_type($value));
    }

    //endregion
    //region Array Information

    /**
     * Returns the number of elements in the array.
     */
    public function count(): int
    {
        return count($this->data);
    }

    /**
     * Check if array has no elements.
     */
    public function isEmpty(): bool
    {
        return empty($this->data);
    }

    /**
     * Check if array has any elements.
     */
    public function isNotEmpty(): bool
    {
        return !empty($this->data);
    }

    /**
     * Check if array contains a specific value.
     *
     * Values match the same way where() does: contains(5) matches '5', but two
     * strings must match exactly. For strict type checks use
     * in_array($value, $arr->toArray(), true).
     */
    public function contains(mixed $value): bool
    {
        $value = is_scalar($value) || $value === null ? $value : self::getRawValue($value); // fast path: skip getRawValue() for plain values
        $value = is_bool($value) ? (int)$value : $value;
        // This comparison repeats 4x across contains()/where()/whereNot()/whereInList() on
        // purpose: a shared helper would need a per-row call, which costs more than the
        // comparison itself. ValueMatchParityTest keeps the copies identical.
        foreach ($this->toArray() as $element) {
            $element = is_bool($element) ? (int)$element : $element;
            $isMatch = match (true) {
                is_string($value) && is_string($element) => $value === $element,
                $value === null || $element === null     => $value === $element,
                default                                  => $value == $element, // PHP 8 numeric comparison, e.g. 1 == '1.00'
            };
            if ($isMatch) {
                return true;
            }
        }

        return false;
    }

    //endregion
    //region Sorting & Filtering

    /**
     * Returns a new SmartArray sorted ascending by values, using PHP sort() function.
     * Only works on flat arrays (throws on nested).
     *
     * $flags sets how values compare, not the direction - sorting is always ascending:
     * - SORT_REGULAR       - default, PHP's normal comparison rules (numbers before strings)
     * - SORT_NUMERIC       - compare as numbers
     * - SORT_STRING        - compare as strings
     * - SORT_NATURAL       - natural order for embedded numbers: "item10" sorts after "item9"
     * - SORT_FLAG_CASE     - case-insensitive, combined with a string flag: SORT_NATURAL|SORT_FLAG_CASE
     * - SORT_ASC/SORT_DESC - throws: direction constants, not comparison flags
     */
    public function sort(int $flags = SORT_REGULAR): static
    {
        $this->assertFlatArray();
        if ($flags === SORT_ASC || $flags === SORT_DESC) {
            throw new InvalidArgumentException("sort(): sorting is always ascending, SORT_ASC/SORT_DESC are directions, not comparison flags. For descending, sort in SQL with ORDER BY ... DESC");
        }

        $sorted = $this->toArray();
        sort($sorted, $flags);
        return new static($sorted, $this->getInternalProperties());
    }

    /**
     * Returns a new SmartArray sorted ascending by the specified field.
     * Works on the rows and ignores other elements; a non-empty array with no rows throws InvalidArgumentException.
     *
     * Rows missing the field sort first: the missing value counts as null for
     * ordering only (like MySQL ORDER BY), and rows are returned unchanged.
     *
     * Numeric row keys are re-indexed; string keys are preserved
     * (array_multisort() default behavior).
     *
     * $flags sets how field values compare, not the direction - sorting is always ascending:
     * - SORT_REGULAR       - default, PHP's normal comparison rules (numbers before strings)
     * - SORT_NUMERIC       - compare as numbers
     * - SORT_STRING        - compare as strings
     * - SORT_NATURAL       - natural order for embedded numbers: "item10" sorts after "item9"
     * - SORT_FLAG_CASE     - case-insensitive, combined with a string flag: SORT_NATURAL|SORT_FLAG_CASE
     * - SORT_ASC/SORT_DESC - throws: direction constants, not comparison flags
     */
    public function sortBy(string $field, int $flags = SORT_REGULAR): static
    {
        $sorted = $this->rows();
        if ($flags === SORT_ASC || $flags === SORT_DESC) {
            throw new InvalidArgumentException("sortBy(): sorting is always ascending, SORT_ASC/SORT_DESC are directions, not comparison flags. For descending, sort in SQL with ORDER BY ... DESC");
        }
        $this->warnIfMissing($field);

        // sort by field value, treating missing fields as null
        $fieldValues = [];
        foreach ($sorted as $row) {
            $fieldValues[] = $row[$field] ?? null;
        }
        array_multisort($fieldValues, SORT_ASC, $flags, $sorted);

        $result             = new static($sorted, $this->getInternalProperties());
        $result->sourceRows = $sorted;
        return $result;
    }

    /**
     * Returns a new SmartArray with duplicate values removed, keeping only the first
     * occurrence of each unique value, and preserving keys.
     * Only works on flat arrays (throws on nested).
     *
     * Values are compared as strings (array_unique() default): 1, '1', and true
     * count as duplicates; '', false, and null count as duplicates of each other.
     */
    public function unique(): static
    {
        $this->assertFlatArray();

        $unique = array_unique($this->toArray());
        return new static($unique, $this->getInternalProperties());
    }

    /**
     * Filters elements using a callback and returns a new SmartArray with the results.
     *
     * The callback receives raw values (arrays, strings, numbers) instead of SmartString or SmartArray
     * objects, and should return true to keep the element, false to remove it.
     * When called without a callback, removes all falsy values (PHP falsy rule: '', '0', 0, null, false).
     *
     * Keys are preserved, like PHP's array_filter(), so a filtered list json_encodes as an
     * object ({"0":...,"2":...}) - chain ->values() first to reindex and get a JSON array.
     *
     *     $active   = $users->filter(fn($row) => $row['status'] === 'active');
     *     $nonEmpty = $values->filter();
     *     $json     = json_encode($values->filter()->values());  // reindex for a JSON array
     *
     * @param callable|null $callback A function($value, $key) that returns true to keep, false to remove.
     * @return static A new SmartArray containing only the elements that passed the test.
     */
    public function filter(?callable $callback = null): static
    {
        $values             = array_filter($this->toArray(), $callback, ARRAY_FILTER_USE_BOTH);
        $result             = new static($values, $this->getInternalProperties());
        $result->sourceRows = $values;
        return $result;
    }

    /**
     * Returns a new SmartArray containing only elements where a field matches a value.
     * Works on the rows and ignores other elements; a non-empty array with no rows throws InvalidArgumentException.
     *
     * How values match: the same answers a SQL WHERE gives, with two exceptions
     * (strings stay case-sensitive, and a non-numeric string never equals 0).
     * - Numbers match numeric strings: where('id', 5) matches '5', where('price', 1) matches '1.00'
     * - Two strings must match exactly: where('zip', '01000') won't match '1000'
     * - null only matches null, like SQL IS NULL (use where('field') for non-empty checks)
     * - true/false mean 1/0, like MySQL checkbox columns: where('active', true) matches 1 and '1'
     *
     * Chain multiple where() calls to filter by multiple fields.
     *
     * With just a field name, keeps rows where that field is non-empty
     * (PHP empty() rule: NULL, false, 0, "0", "", and missing fields are empty).
     *
     *     $active   = $users->where('status', 'active');
     *     $admins   = $users->where('status', 'active')->where('role', 'admin');
     *     $featured = $products->where('featured');
     *
     * @param array|string $field Field name to compare, or associative array of field=>value pairs (deprecated)
     * @param mixed        $value Value to match (supports SmartString, automatically unwrapped)
     * @return static A new SmartArray containing only matching elements
     */
    public function where(array|string $field, mixed $value = null): static
    {
        $rows = $this->rows();

        // Single-argument syntax: where('field') keeps rows where the field is non-empty
        if (is_string($field) && func_num_args() === 1) {
            $this->warnIfMissing($field);
            // This loop repeats 4x across where()/whereNot() on purpose: a shared helper
            // would need a per-row closure call, which costs more than it saves. If you
            // change one copy, change all four.
            $matches = [];
            foreach ($rows as $key => $row) {
                if (!empty($row[$field])) {
                    $matches[$key] = $row;
                }
            }

            $result             = new static($matches, $this->getInternalProperties());
            $result->sourceRows = $matches;
            return $result;
        }

        // Two-argument syntax: where('field', value)
        if (is_string($field) && func_num_args() === 2) {
            $this->warnIfMissing($field);
            $value   = is_scalar($value) || $value === null ? $value : self::getRawValue($value); // fast path: skip getRawValue() for plain values
            $value   = is_bool($value) ? (int)$value : $value;
            // loop repeated 4x, comparison repeated 4x - see the first where() loop and contains() for why
            $matches = [];
            foreach ($rows as $key => $row) {
                if (!array_key_exists($field, $row)) {
                    continue;
                }
                $rowValue = $row[$field];
                $rowValue = is_bool($rowValue) ? (int)$rowValue : $rowValue;
                $isMatch  = match (true) {
                    is_string($value) && is_string($rowValue) => $value === $rowValue,
                    $value === null || $rowValue === null     => $value === $rowValue,
                    default                                   => $value == $rowValue, // PHP 8 numeric comparison, e.g. 1 == '1.00'
                };
                if ($isMatch) {
                    $matches[$key] = $row;
                }
            }

            $result             = new static($matches, $this->getInternalProperties());
            $result->sourceRows = $matches;
            return $result;
        }

        // Deprecated array syntax: where(['field' => value, ...])
        return $this->deprecatedWhereArraySyntax($field);
    }

    /**
     * Returns a new SmartArray excluding elements where a field matches a value.
     * The inverse of where(). Works on the rows and ignores other elements; a
     * non-empty array with no rows throws InvalidArgumentException.
     *
     * Matches values the same way where() does.
     *
     * With just a field name, keeps rows where that field is empty
     * (PHP empty() rule: NULL, false, 0, "0", "", and missing fields are empty).
     *
     *     $otherPages = $pages->whereNot('num', $currentPage->num);
     *     $published  = $articles->whereNot('status', 'draft');
     *     $unfeatured = $products->whereNot('featured');
     *
     * @param string $field Field name to compare
     * @param mixed  $value Value to exclude
     * @return static A new SmartArray excluding matching elements
     */
    public function whereNot(string $field, mixed $value = null): static
    {
        $rows = $this->rows();
        $this->warnIfMissing($field);

        // Single-argument syntax: whereNot('field') keeps rows where the field is empty
        if (func_num_args() === 1) {
            // repeated 4x, see the first where() loop for why
            $matches = [];
            foreach ($rows as $key => $row) {
                if (empty($row[$field])) {
                    $matches[$key] = $row;
                }
            }

            $result             = new static($matches, $this->getInternalProperties());
            $result->sourceRows = $matches;
            return $result;
        }

        $value   = is_scalar($value) || $value === null ? $value : self::getRawValue($value); // fast path: skip getRawValue() for plain values
        $value   = is_bool($value) ? (int)$value : $value;
        // loop repeated 4x, comparison repeated 4x - see the first where() loop and contains() for why
        $matches = [];
        foreach ($rows as $key => $row) {
            if (!array_key_exists($field, $row)) {
                $matches[$key] = $row;
                continue;
            }
            $rowValue = $row[$field];
            $rowValue = is_bool($rowValue) ? (int)$rowValue : $rowValue;
            $isMatch  = match (true) {
                is_string($value) && is_string($rowValue) => $value === $rowValue,
                $value === null || $rowValue === null     => $value === $rowValue,
                default                                   => $value == $rowValue, // PHP 8 numeric comparison, e.g. 1 == '1.00'
            };
            if (!$isMatch) {
                $matches[$key] = $row;
            }
        }

        $result             = new static($matches, $this->getInternalProperties());
        $result->sourceRows = $matches;
        return $result;
    }

    /**
     * Returns elements where a tab-separated list field contains the specified value.
     * Matches discrete values within tab-delimited fields (e.g., checkbox groups,
     * multi-select fields). Does not perform substring matching.
     * Works on the rows and ignores other elements; a non-empty array with no rows
     * throws InvalidArgumentException.
     *
     * Handles both delimited format ("\tmenu\tfooter\t") and plain single values ("menu").
     * Plain single values match the same way where() does.
     *
     *     $menuPages   = $pages->whereInList('show_on', 'menu');
     *     $footerPages = $pages->whereInList('show_on', 'footer');
     *
     * @param string $field Field name containing tab-separated values
     * @param mixed  $value Value to search for (exact match, not substring)
     * @return static A new SmartArray containing only matching elements
     *
     * @noinspection SpellCheckingInspection
     */
    public function whereInList(string $field, mixed $value): static
    {
        $rows = $this->rows();
        $this->warnIfMissing($field);
        if (!is_scalar($value) && $value !== null) { // fast path: skip getRawValue() for plain values
            $value = self::getRawValue($value);
            if (!is_scalar($value) && $value !== null) {
                throw new InvalidArgumentException("whereInList(): expected a single value to match, got " . get_debug_type($value));
            }
        }
        if (is_string($value) && str_contains($value, "\t")) { // a tab can't be part of one value - it's the list separator
            throw new InvalidArgumentException("whereInList(): expected a single value to match, got a tab-separated list");
        }
        $value   = is_bool($value) ? (int)$value : $value;
        $needle  = "\t$value\t"; // tab-list membership; plain values compare typed below, like where()
        $matches = [];
        foreach ($rows as $key => $row) {
            if (!isset($row[$field])) { // null and missing both mean "nothing selected" for list fields
                continue;
            }
            $rowValue = $row[$field];
            if (is_string($rowValue) && $value !== null && str_contains($rowValue, $needle)) {
                $matches[$key] = $row;
                continue;
            }
            // comparison repeated 4x - see contains() for why
            $rowValue = is_bool($rowValue) ? (int)$rowValue : $rowValue;
            $isMatch  = match (true) {
                is_string($value) && is_string($rowValue) => $value === $rowValue,
                $value === null || $rowValue === null     => $value === $rowValue,
                default                                   => $value == $rowValue, // PHP 8 numeric comparison, e.g. 1 == '1.00'
            };
            if ($isMatch) {
                $matches[$key] = $row;
            }
        }

        $result             = new static($matches, $this->getInternalProperties());
        $result->sourceRows = $matches;
        return $result;
    }

    //endregion
    //region Array Transformation

    /**
     * Recursively converts SmartArray back to a standard PHP array with original values.
     *
     * Nested SmartArrays convert to arrays; scalars and nulls return as-is.
     * No other type can appear.
     *
     * @return array An array representation of the object's elements with original values.
     */
    public function toArray(): array
    {
        // Serve the plain-array snapshot while provably fresh: every write clears the
        // root's snapshot (see $sourceRows), so the root still having one means no
        // write has happened anywhere in this result set's family
        if ($this->sourceRows !== null && ($this->root === $this || $this->root->sourceRows !== null)) {
            return $this->sourceRows;
        }

        // Flat arrays (no child rows) hand back internal data as-is: PHP arrays are
        // copy-on-write, so this is O(1) and callers can't affect internal storage
        if (!$this->hasRows) {
            return $this->data;
        }

        $array = [];
        foreach ($this->data as $key => $value) {  // $this->data so getIterator doesn't convert to SmartStrings
            $array[$key] = $value instanceof self ? $value->toArray() : $value;
        }

        return $array;
    }

    /**
     * Returns a new SmartArray containing the keys of this SmartArray.
     */
    public function keys(): static
    {
        $keys = array_keys($this->data);
        return new static($keys, $this->getInternalProperties());
    }

    /**
     * Returns a new SmartArray containing the values, re-indexed numerically.
     */
    public function values(): static
    {
        $values             = array_values($this->toArray());
        $result             = new static($values, $this->getInternalProperties());
        $result->sourceRows = $values;
        return $result;
    }

    /**
     * Creates a new SmartArray indexed by the specified field.
     *
     * Works on the rows and ignores other elements; a non-empty array with no rows
     * throws InvalidArgumentException.
     *
     * Rows with a null or missing field value index under '' (PHP's array-key
     * form of null). Duplicate values: last row wins.
     *
     * Float values throw - floats don't make reliable array keys, so convert them
     * to strings first. Integers and integer-like strings key as ints (PHP
     * array-key rules), booleans as 1/0.
     *
     *     $users = new SmartArray([
     *         ['id' => 1, 'name' => 'John', 'email' => 'john@example.com', 'city' => 'New York'],
     *         ['id' => 2, 'name' => 'Jane', 'email' => 'jane@example.com', 'city' => 'New York'],
     *         ['id' => 3, 'name' => 'Mike', 'email' => 'mike@example.com', 'city' => 'Vancouver'],
     *     ]);
     *
     *     // Single row per key, no duplicates
     *     $emailToUser = $users->indexBy('email'); // Result:
     *     [
     *         'john@example.com' => ['id' => 1, 'name' => 'John', 'email' => 'john@example.com', 'city' => 'New York'],
     *         'jane@example.com' => ['id' => 2, 'name' => 'Jane', 'email' => 'jane@example.com', 'city' => 'New York'],
     *         'mike@example.com' => ['id' => 3, 'name' => 'Mike', 'email' => 'mike@example.com', 'city' => 'Vancouver'],
     *     ]
     *
     *     // Single row per key, duplicates overwrite
     *     $emailToUser = $users->indexBy('city'); // Result:
     *     [
     *         'New York'  => ['id' => 2, 'name' => 'Jane', 'email' => 'jane@example.com', 'city' => 'New York'],
     *         'Vancouver' => ['id' => 3, 'name' => 'Mike', 'email' => 'mike@example.com', 'city' => 'Vancouver']
     *     ]
     *
     * @param string $field The field name to index the rows by.
     * @return static A new SmartArray indexed by the specified field.
     * @throws InvalidArgumentException If a non-empty array has no rows, or the field has float values.
     */
    public function indexBy(string $field): static
    {
        $rows = $this->rows();
        $this->warnIfMissing($field);

        // Index by field; rows with a null or missing value index under '' (duplicates: last wins)
        $values = [];
        foreach ($rows as $row) {
            $key = $row[$field] ?? '';
            if (is_float($key)) {
                throw new InvalidArgumentException("indexBy(): `$field` has float values, convert them to strings first");
            }
            $values[$key] = $row; // PHP keys natively: bools as 1/0, numeric strings as ints
        }

        $result             = new static($values, $this->getInternalProperties());
        $result->sourceRows = $values;
        return $result;
    }

    /**
     * Creates a new SmartArray grouped by the specified field.
     *
     * Works on the rows and ignores other elements; a non-empty array with no rows
     * throws InvalidArgumentException.
     *
     * Rows with a null or missing field value group under '' (PHP's array-key
     * form of null), like SQL GROUP BY keeps a NULL group. No rows are dropped.
     *
     * Float values throw - floats don't make reliable array keys, so convert them
     * to strings first. Integers and integer-like strings key as ints (PHP
     * array-key rules), booleans as 1/0.
     *
     *     $users = new SmartArray([
     *         ['id' => 1, 'name' => 'John', 'email' => 'john@example.com', 'city' => 'New York'],
     *         ['id' => 2, 'name' => 'Jane', 'email' => 'jane@example.com', 'city' => 'New York'],
     *         ['id' => 3, 'name' => 'Mike', 'email' => 'mike@example.com', 'city' => 'Vancouver'],
     *     ]);
     *
     *     // Multiple rows per key
     *     $cityToUsers = $users->groupBy('city'); // Result:
     *     [
     *         'New York' => [
     *             ['id' => 1, 'name' => 'John', 'email' => 'john@example.com', 'city' => 'New York'],
     *             ['id' => 2, 'name' => 'Jane', 'email' => 'jane@example.com', 'city' => 'New York'],
     *         ],
     *         'Vancouver' => [
     *             ['id' => 3, 'name' => 'Mike', 'email' => 'mike@example.com', 'city' => 'Vancouver'],
     *         ],
     *     ]
     *
     * @param string $field The field name to group the rows by.
     * @return static A new SmartArray grouped by the specified field.
     * @throws InvalidArgumentException If a non-empty array has no rows, or the field has float values.
     */
    public function groupBy(string $field): static
    {
        $rows = $this->rows();
        $this->warnIfMissing($field);

        $values = [];
        foreach ($rows as $row) {
            $key = $row[$field] ?? '';
            if (is_float($key)) {
                throw new InvalidArgumentException("groupBy(): `$field` has float values, convert them to strings first");
            }
            $values[$key][] = $row; // PHP keys natively: bools as 1/0, numeric strings as ints
        }

        $result             = new static($values, $this->getInternalProperties());
        $result->sourceRows = $values;
        return $result;
    }

    /**
     * Extracts the column at a specific position from each row, ignoring key names.
     * Particularly useful for MySQL results where key names are unpredictable, like SHOW TABLES.
     * Use column() for extraction by key; columnAt() is by position.
     * Works on the rows and ignores other elements; a non-empty array with no rows
     * throws InvalidArgumentException.
     *
     * MySQL `SHOW TABLES LIKE 'cms_%'` returns:
     *
     *     [
     *         ['Tables_in_yourDbName (cms_%)' => 'cms_accounts'],
     *         ['Tables_in_yourDbName (cms_%)' => 'cms_settings'],
     *         ['Tables_in_yourDbName (cms_%)' => 'cms_pages'],
     *     ]
     *
     *     $tables = $resultSet->columnAt(0);   // Position 0 (first column): Returns ["cms_accounts", "cms_settings", "cms_pages"]
     *
     * @param int $index Zero-based position (supports negative indices: -1=last)
     * @return static A new SmartArray containing the extracted values.
     */
    public function columnAt(int $index): static
    {
        $values = [];
        foreach ($this->rows() as $row) {
            $count    = count($row);
            $rowIndex = ($index < 0) ? $count + $index : $index; // Convert negative indexes to positive

            if ($rowIndex >= 0 && $rowIndex < $count) {
                $values[] = array_values($row)[$rowIndex];
            }
        }
        return new static($values, $this->getInternalProperties());
    }

    /**
     * Mirrors PHP's array_column() - extract a column of values, optionally indexed by another column.
     * Works on the rows and ignores other elements; a non-empty array with no rows
     * throws InvalidArgumentException.
     *
     * Index keys follow indexBy() rules in both shapes, not array_column()'s: rows
     * missing the index field key under '' (last wins) instead of getting
     * auto-numbered keys that look like real field values, float values throw
     * (convert them to strings first) instead of truncating, and bools key as 1/0.
     *
     *     $users = new SmartArray([
     *         ['id' => 10, 'name' => 'John', 'email' => 'john@example.com'],
     *         ['id' => 20, 'name' => 'Jane', 'email' => 'jane@example.com'],
     *     ]);
     *     $users->column('name');       // ['John', 'Jane']
     *     $users->column('name', 'id'); // [10 => 'John', 20 => 'Jane']
     *     $users->column(null, 'id');   // whole rows keyed by id, same as ->indexBy('id')
     *     $users->column(null);         // whole rows renumbered 0..n, like array_column($rows, null)
     *
     * @param int|string|null $columnKey Column to extract (null = entire rows, keyed by $indexKey)
     * @param int|string|null $indexKey  Column to use as array keys
     * @return static
     */
    public function column(int|string|null $columnKey, int|string|null $indexKey = null): static
    {
        $rows = $this->rows(); // run the row check here so a flat-array error names column(), not indexBy()

        if ($columnKey === null && $indexKey !== null) {
            return $this->indexBy((string)$indexKey);
        }


        if ($columnKey !== null) {
            $this->warnIfMissing($columnKey);
        }

        if ($indexKey === null) {
            $values = array_column($rows, $columnKey);
        }
        else {
            // Same key rules as indexBy(), which array_column() doesn't follow: missing
            // index values key under '' instead of auto-numbering, floats throw instead
            // of truncating, bools key as 1/0
            $values = [];
            foreach ($rows as $row) {
                if (!array_key_exists($columnKey, $row)) {
                    continue; // same as array_column(): no column value, no entry
                }
                $key = $row[$indexKey] ?? '';
                if (is_float($key)) {
                    throw new InvalidArgumentException("column(): `$indexKey` has float values, convert them to strings first");
                }
                $values[$key] = $row[$columnKey]; // PHP keys natively: bools as 1/0, numeric strings as ints
            }
        }
        $result             = new static($values, $this->getInternalProperties());
        $result->sourceRows = $values;
        return $result;
    }

    /**
     * Joins the elements of the SmartArray into a single string with a specified separator.
     *
     * This method works on flat SmartArrays only.
     *
     *     $arr = SmartArray::new(['apple', 'banana', 'cherry']);
     *     $result = $arr->implode(', '); // Returns string: "apple, banana, cherry"
     *
     *     $arr = SmartArrayHtml::new(['apple', 'banana', 'cherry']);
     *     $result = $arr->implode(', '); // Returns SmartString: "apple, banana, cherry"
     *
     * @param string $separator The string to use as a separator between elements.
     * @return SmartString|string Returns string for SmartArray, SmartString for SmartArrayHtml.
     * @throws InvalidArgumentException If the SmartArray is nested.
     */
    public function implode(string $separator = ''): SmartString|string
    {
        $this->assertFlatArray();

        $value = implode($separator, $this->toArray()); // implode casts int/float/bool/null to string itself, same results as strval

        return $this->useSmartStrings ? new SmartString($value) : $value;
    }

    /**
     * Returns the array as JSON that's safe to print inside a <script> block.
     *
     *     $cities = DB::select('cities');  // Vancouver BC, Victoria BC, Montréal QC
     *     echo "<script>let names = {$cities->column('name')->jsonEncode()};</script>";
     *     // <script>let names = ["Vancouver","Victoria","Montr\u00e9al"];</script>  JavaScript reads \u00e9 as é
     *
     * JSON array or object: keys 0, 1, 2 with no gaps give an array, anything else gives an
     * object, the same as json_encode(). where(), whereNot(), whereInList(), filter() and
     * unique() keep the original keys, so end those chains with ->values() to get an array.
     * Add it even if the output already looks right: removing only the last rows leaves no gap,
     * so the same code can give an array one day and an object the next.
     *
     *     ->column('province')->unique()            →  {"0":"BC","2":"QC"}               // key 1 is gone, so it's an object
     *     ->column('province')->unique()->values()  →  ["BC","QC"]
     *     ->where('active', 1)->values()            →  [{"num":7,...},{"num":3,...}]
     *     ->where('active', 1)->sortBy('name')      →  [{"num":3,...},{"num":7,...}]     // sortBy(), sort() and column() renumber
     *     ->column('name', 'num')                   →  {"7":"Vancouver","5":"Victoria",...}
     *     ->groupBy('province')                     →  {"BC":[{...},{...}],"QC":[{...}]}
     *     ->first()                                 →  {"num":7,"name":"Vancouver",...}
     *
     * - An empty array returns `[]`, and first() on an empty array returns `null`
     * - Values are the originals, not HTML-encoded, and encode exactly as SmartString's jsonEncode()
     *   does: `"` `'` `<` `>` `&` and every non-ASCII character become \uXXXX, bad UTF-8 bytes
     *   become � (U+FFFD), and INF and NAN become null
     * - In a double-quoted HTML attribute, wrap it in htmlspecialchars(): JSON has its own `"` characters
     *
     * @return string JSON in plain ASCII, valid as a JavaScript expression
     * @throws RuntimeException If replacing bad UTF-8 bytes makes two keys identical
     * @throws JsonException If the array is nested more than 512 levels deep
     */
    public function jsonEncode(): string
    {
        // Keep the flags in sync with SmartString::jsonEncode(), ConversionTest compares the output
        $flags = JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        return json_encode($this, $flags);
    }

    /**
     * Applies a callback to each element *as raw PHP values* (i.e., unwrapped scalars/arrays)
     * and returns a new SmartArray with the results. Preserves array keys.
     *
     * Callback arguments: Closures receive ($value, $key) unless they wrap a PHP
     * built-in; every other form receives just ($value). Built-ins get one argument
     * because extra arguments break them: strtoupper() throws ArgumentCountError,
     * intval() would read $key as its $base parameter.
     *
     * Built-ins that require a string throw TypeError on null or numeric elements;
     * chain ->map('strval') first to convert.
     *
     *     $rows->map(strtoupper(...));           // ($value) only - internal function
     *     $rows->map('strtoupper');              // ($value) only - internal function
     *     $rows->map(fn($v) => ucfirst($v));     // ($value, $key) - unused args are ignored
     *     $rows->map(fn($v, $k) => "$k: $v");    // ($value, $key)
     *     $rows->map(slugify(...));              // ($value, $key) - user code ignores extras
     *
     *     $arr   = new SmartArray(['apple', 'banana', 'cherry']);
     *     $upper = $arr->map(fn(string $fruit) => strtoupper($fruit));
     *     // $upper is now a SmartArray: ['APPLE', 'BANANA', 'CHERRY']
     *
     *     $nested = new SmartArray([['a' => 1], ['a' => 2]]);
     *     $values = $nested->map(fn(array $item) => $item['a']);
     *     // $values is now a SmartArray: [1, 2]
     *
     * @param callable $callback A function/callable to transform each element.
     * @return static A new SmartArray containing the transformed elements.
     */
    public function map(callable $callback): static
    {
        // Pass ($value, $key) only to Closures that don't wrap built-ins: built-ins throw on
        // extra args (strtoupper) or misread $key as a real parameter (intval's $base)
        $passKey = $callback instanceof Closure && !(new ReflectionFunction($callback))->isInternal();

        $newArray = [];
        foreach ($this->toArray() as $key => $rawValue) {
            $newArray[$key] = $passKey ? $callback($rawValue, $key) : $callback($rawValue);
        }

        return new static($newArray, $this->getInternalProperties());
    }

    /**
     * Merges the SmartArray with one or more arrays or SmartArrays.
     * Numeric keys are renumbered, string keys are overwritten by later values.
     *
     *     $arr1 = SmartArray::new(['a' => 1, 'b' => 2]);
     *     $arr2 = ['b' => 3, 'c' => 4];
     *     $arr3 = SmartArray::new(['d' => 5]);
     *
     *     $result = $arr1->merge($arr2, $arr3);
     *     // ['a' => 1, 'b' => 3, 'c' => 4, 'd' => 5]
     *
     * @param array|SmartArrayBase|SmartNull ...$arrays Arrays to merge with (SmartNull merges as empty)
     * @return static Returns a new SmartArray with the merged results
     */
    public function merge(array|SmartArrayBase|SmartNull ...$arrays): static
    {
        // Convert SmartArrays to arrays; SmartNull (missing key) merges as empty
        $arrays = array_map(static fn($array) => self::getRawValue($array) ?? [], $arrays);
        $merged             = array_merge($this->toArray(), ...$arrays);
        $result             = new static($merged, $this->getInternalProperties());
        $result->sourceRows = $merged;
        return $result;
    }

    //endregion
    //region Database Operations

    /**
     * Get mysqli result information for the last database query.
     * Returns specified property (affected_rows, insert_id) or array of all properties if no property specified.
     *
     * Keep in sync with SmartNull::mysqli(), which answers the same call on missing values.
     */
    public function mysqli(?string $property = null): int|string|null|array
    {
        if (is_null($property)) {
            return $this->mysqli;
        }

        return $this->mysqli[$property] ?? null;
    }

    /**
     * Lazy-load related data using the registered load handler.
     * Returns SmartNull if the array is empty.
     *
     *     $user->load('orders');   // SmartArray of related orders
     *
     * @param string $field The relationship field name to load.
     * @return static|SmartNull Loaded data as SmartArray, or SmartNull if array is empty.
     * @throws RuntimeException If no load handler is set or called on a record set.
     * @throws InvalidArgumentException If the field name is empty or invalid.
     */
    public function load(string $field): static|SmartNull
    {
        // return SmartNull if array is empty (or is SmartNull already)
        if (empty($this->data)) {
            return $this->newSmartNull();
        }

        // get load handler
        $loadHandler = $this->loadHandler;

        // error checking
        match (true) {
            !$loadHandler                        => throw new RuntimeException("load(): no load handler is set. Handlers are normally provided by the database layer (ZenDB); arrays created directly don't have one."),
            !is_callable($loadHandler)           => throw new RuntimeException("Load handler is not callable"),
            $field === ''                        => throw new InvalidArgumentException("Field name is required for load() method."),
            (bool)preg_match('/[^\w-]/', $field) => throw new InvalidArgumentException("Field name contains invalid characters: $field"),
            $this->isNested()                    => throw new RuntimeException("Cannot call load() on record set, only on a single row."),
            default                              => null,
        };

        // get handler output
        $result = $loadHandler($this, $field);
        if ($result === false) {
            throw new Error("Load handler doesn't support field `$field`\n" . self::occurredInFile());
        }

        // output error checking
        if (!is_array($result) || count($result) !== 2) {
            throw new Error("Load handler must return [rows, mysqliProperties] or false, got " . get_debug_type($result));
        }
        [$array, $mysqliProperties] = $result; // Get new array data
        match (true) {
            !is_array($array)            => throw new Error("Load handler must return an array as the first argument"),
            !is_array($mysqliProperties) => throw new Error("Load handler must return an array as the second argument"),
            default                      => null,
        };

        // return new SmartArray
        return new static($array, [
            'useSmartStrings' => $this->useSmartStrings, // persist smart strings setting
            'loadHandler'     => $this->loadHandler,     // persist load handler
            'mysqli'          => $mysqliProperties,
            //'root'          => // skipped, set by constructor to self
            //'parent'        => // skipped, instance defaults are accurate for root array
            //'position'      => // skipped, instance defaults are accurate for root array
        ]);
    }

    /**
     * Return the root SmartArray object for nested arrays, or the current object if not nested.
     *
     * Exists for load handlers, which use it to batch-cache values across sibling
     * rows (e.g., $row->root()->column($field) to collect every row's foreign keys
     * in one query). Not needed in templates.
     *
     * Mode conversions never change the root: asRaw() and asHtml() build a new
     * object and modify nothing else, so root() always returns the result set in
     * the class it was created as. Convert an HTML row to raw and root() is still
     * the SmartArrayHtml result set it came from.
     *
     * @internal
     */
    public function root(): SmartArrayBase
    {
        return $this->root;
    }

    //endregion
    //region Debugging and Help

    /**
     * Displays diagnostic output: array contents, mysqli metadata, and object properties.
     *
     * If a load handler is set, calls it for every key to annotate loadable
     * relations - with a database-backed handler this can run one query per key.
     *
     * @param int $debugLevel 0 for compact, 1+ for verbose with type info and object IDs
     */
    public function debug(int $debugLevel = 0): void
    {
        // show data header
        $className = static::class;
        $output    = match ($this->useSmartStrings) {
            true  => "$className - Values are returned as **SmartStrings** on access\n\n",
            false => "$className - Values are returned **as-is** on access (no extra encoding)\n\n",
        };

        // Show mysqli query
        if ($this->mysqli('query')) {
            $query  = preg_replace("/^/m", "    ", $this->mysqli('query')); // indent query
            $output .= "MySQL Query:\n$query\n\nArray ";
        }

        // show data
        $output .= self::prettyPrintR($this, $debugLevel);

        // Show mysqli metadata
        if ($this->mysqli()) {
            $output   .= "\n";
            $metadata = $this->mysqli();
            if (array_key_exists('query', $metadata)) {
                $metadata['query'] = preg_replace("/\s+/", " ", trim((string)$metadata['query'])); // remove extra spaces
            }
            $output .= self::prettyPrintR($metadata, $debugLevel, 0, "MySQLi Metadata ");
        }

        // show properties
        if ($debugLevel > 0) {
            $output             .= "\n";
            $properties         = $this->getInternalProperties(); // gets public properties
            $rootShort          = self::stripNamespace(get_debug_type($properties['root']));
            $properties['root'] = get_debug_type($properties['root']) . " #" . spl_object_id($properties['root']);
            $propertiesOutput   = self::prettyPrintR($properties, $debugLevel, 0, "Object Properties");
            $propertiesOutput   = preg_replace("/^(\s+'root'\s+=> ).*?(\d+).*?$/m", "$1$rootShort #$2", $propertiesOutput); // format root property as: SmartArrayHtml #123
            $output             .= $propertiesOutput; // regex runs on the properties block only so a data row keyed 'root' prints untouched
        }

        $output .= "\n";
        echo self::xmpWrap($output);
    }

    private static function prettyPrintR(mixed $var, int $debugLevel = 0, int $depth = 0, string $keyPrefix = '', string $loadComment = ""): array|string|null
    {
        $indent        = $depth ? '    ' : '';
        $commentOffset = $debugLevel > 0 ? 81 - (strlen($indent) * $depth) : 0;

        // get var type
        $debugType = self::stripNamespace(get_debug_type($var));
        $comment   = $debugLevel > 0 ? " // $debugType" : "";

        // get output

        if ($var instanceof self || is_array($var)) {
            $arrayCopy    = is_array($var) ? $var : $var->data;
            $maxKeyLength = max(array_map('strlen', array_filter(array_keys($arrayCopy), 'is_string')) + [0]) + 2; // skip numeric keys

            if ($debugLevel > 0 && $var instanceof self) {
                $self    = $var === $var->root() ? " (self)" : "";
                $comment = rtrim($comment) . sprintf(" #%s, Root #%s%s", spl_object_id($var), spl_object_id($var->root()), $self);
            }

            $output = sprintf("%-{$commentOffset}s%s\n", $keyPrefix . "[", $comment);
            foreach ($arrayCopy as $key => $value) {
                $wrappedKey    = is_int($key) ? "[$key]" : "'$key'";
                $thisKeyPrefix = str_pad($wrappedKey, $maxKeyLength) . " => ";

                // add load comment for keys the handler resolves; without a handler (or for
                // int keys, which load() doesn't take) there is nothing to probe
                $loadComment = "";
                if ($var instanceof self && $var->loadHandler && is_string($key)) {
                    $loadResult = false;
                    try {
                        $loadResult = $var->load($key);
                    } catch (Throwable) {
                        // ignore errors
                    }
                    if ($loadResult !== false && !$loadResult instanceof SmartNull) {
                        $loadComment = " // ->load('$key') for more";
                    }
                }

                // get output
                $output .= self::prettyPrintR($value, $debugLevel, $depth + 1, $thisKeyPrefix, $loadComment);
            }
            // Remove the formatter's own trailing comma from the last element. In compact
            // mode only nested "]," gets one - scalar lines print raw and unquoted, so a
            // wider match would eat a comma that ends the data itself
            $output = $debugLevel > 0
                ? preg_replace("|,(\s*//.*)?$|", " $1", $output)
                : preg_replace("|\],$|", "] ", $output);
            $output .= $depth ? "],\n" : "]\n"; // skip trailing comma on top level
        } elseif (is_scalar($var) || is_null($var)) {
            $hasTabs     = is_string($var) && str_contains($var, "\t");
            $varExport   = match (true) {
                is_null($var) => "null",
                is_bool($var) => $var ? "true" : "false",
                !$debugLevel  => $var,                                         // Show raw values without quotes for compact mode
                $hasTabs      => '"' . addcslashes($var, "\t\"\0\$\\") . '"',  // Show tabs as \t for readability
                default       => var_export($var, true),
            };
            $varExport   .= $debugLevel ? "," : "";                                         // add trailing comma for debug mode > 0
            $loadComment = str_repeat(" ", max(12 - strlen($varExport), 0)) . $loadComment; // line up after common short value lengths
            $output      = str_pad("$keyPrefix$varExport$loadComment", $commentOffset) . "$comment\n";
        } else {
            // Anything else prints as its type, e.g. the loadHandler Closure in the
            // debug(1) properties block - debug output describes, it never throws
            $output = str_pad("$keyPrefix$debugType,", $commentOffset) . "$comment\n";
        }

        // Indent each line
        return preg_replace("/^/m", $indent, $output);
    }

    /**
     * Shows just the element data in print_r() and var_dump() output, hiding internal
     * properties. The class name PHP prints on every dumped object identifies the mode
     * (SmartArray vs SmartArrayHtml); use ->debug() for exact types and metadata.
     * Comment out this method to see all internal properties while debugging.
     */
    public function __debugInfo(): array
    {
        return $this->data;
    }

    /**
     * Magic method for property access: $array->key
     *
     * This is the preferred way to access array elements.
     * For keys with special characters or numeric keys, use ->{'key'} instead.
     */
    public function __get(string $name): static|SmartString|SmartNull|string|int|float|bool|null
    {
        // Speed: SmartString comes before SmartNull in the return type on purpose. PHP checks
        // the class names in order, and a class that isn't loaded yet costs a full failed
        // lookup on every call. SmartNull loads only when a missing key is read, so with the
        // other order every field read on most pages paid ~5% for nothing. Same order in the
        // other accessors (first, last, at, getElement, offsetGet, nth, get).

        // Speed: this is the library's hottest path ($row->column in templates), so the
        // usual getElement() -> offsetExists() call chain is inlined here as one lookup.
        // - same behavior as getElement(), which all other accessors still use
        // - 6-54% faster across PHP 8.1-8.5 on all 5 platforms
        // - full results: SmartString repo, .github/scripts/speed-results.md (test: arr-get)

        // Look up the value; ?? handles missing keys, array_key_exists catches stored nulls
        $value = $this->data[$name] ?? null;
        if ($value !== null || array_key_exists($name, $this->data)) {
            // Wrap in SmartString unless it's a nested SmartArray (the only object type setElement() stores)
            return $this->useSmartStrings && !is_object($value)
                ? new SmartString($value)
                : $value;
        }

        // Key doesn't exist: warn if this is a result-set row (see warnIfMissing)
        $this->warnIfMissing($name, isOffset: true);
        return $this->newSmartNull();
    }

    /**
     * Magic method for property assignment: $array->key = $value
     *
     * This is the preferred way to set array elements.
     * For keys with special characters or numeric keys, use ->{'key'} = $value instead.
     */
    public function __set(string $name, mixed $value): void
    {
        $this->setElement($name, $value);
    }

    /**
     * Magic method for isset($array->key), empty($array->key), and $array->key ?? $default.
     *
     * Stored nulls read as missing, matching plain PHP arrays, so ?? fallbacks fire on
     * them. Direct access still returns the stored null; use ->keys()->contains('key')
     * to ask whether the key itself exists.
     */
    public function __isset(string $name): bool
    {
        return isset($this->data[$name]);
    }

    /**
     * Magic method for unset($array->key)
     */
    public function __unset(string $name): void
    {
        $this->invalidateSourceRows();
        unset($this->data[$name]);
    }

    //endregion
    //region Error Handling

    /**
     * The handler set with set404Handler(), or null for the built-in page.
     */
    private static ?Closure $notFoundHandler = null;

    /**
     * True while the handler runs, so an or404() on the handler's own page prints
     * the built-in page instead of calling the handler again.
     */
    private static bool $inNotFoundHandler = false;

    /**
     * Shows your own page when or404() finds an empty array, instead of the built-in
     * "Not Found" page. Call it once at startup. or404() sends the 404 status before
     * calling the handler and exits after it returns, so the handler only prints the page.
     *
     * SmartArray and SmartArrayHtml share one handler. SmartString keeps its own, which
     * field guards and ->first()->or404() on an empty SmartArrayHtml result use, so set both.
     *
     * SECURITY: the handler gets the message as plain text. HTML-encode it before printing.
     *
     *     $show404 = function (?string $text): void {
     *         $message = SmartString::new($text ?? "We couldn't find that page.");  // encodes itself when echoed
     *         include __DIR__ . '/404.php';                                         // your page template, which echoes $message
     *     };
     *     SmartArray::set404Handler($show404);
     *     SmartString::set404Handler($show404);
     *     SmartArray::set404Handler(null);       // back to the built-in page
     *
     * @param callable|null $callback Gets or404()'s message as plain text, or null when it has none
     * @return Closure|null The handler set before, or null
     */
    public static function set404Handler(?callable $callback): ?Closure
    {
        $previous              = self::$notFoundHandler;
        self::$notFoundHandler = $callback !== null ? Closure::fromCallable($callback) : null;
        return $previous;
    }

    /**
     * Sends a 404 header and message if the array is empty, then exits with status 1
     * so shell scripts and cron jobs see the failure. With set404Handler() set, the
     * handler prints the page instead and gets $text as plain text.
     *
     * Any page output that's still buffered is thrown away first, so the 404 page shows on
     * its own. A buffer PHP won't let us remove keeps its content, and the 404 page prints
     * after it. If output already went to the browser, the 404 page still prints, but the
     * HTTP status can't change anymore and stays whatever was already sent (usually 200).
     *
     * @param string|SmartString|SmartNull|null $text Plain-text message. The built-in page HTML-encodes it and defaults to "The requested URL was not found on this server."; a set404Handler() handler gets it unencoded, or null.
     * @return static Returns $this if not empty, exits with 404 if empty
     */
    public function or404(string|SmartString|SmartNull|null $text = null): static
    {
        if (!empty($this->data)) {
            return $this;
        }

        // Headers can only be sent before any output. If the page already started printing, skip
        // them: the visitor still gets the 404 page, under a 200 status instead of a PHP
        // "headers already sent" warning.
        if (!headers_sent()) {
            http_response_code(404);
            header("Content-Type: text/html; charset=utf-8");
        }
        // Throw away buffered output that hasn't been sent yet, so the 404 page shows on its own.
        // Loop until ob_end_clean() returns false, not until ob_get_level() is 0: a buffer started
        // without PHP_OUTPUT_HANDLER_REMOVABLE can't be closed, so a level check would loop forever.
        while (@ob_end_clean()) {
        }
        $text = is_string($text) ? $text : self::getRawValue($text); // fast path: skip getRawValue() for plain values
        $text = $text === null ? null : (string)$text;               // SmartNull stays null; a SmartString number or bool becomes text
        if (self::$notFoundHandler !== null && !self::$inNotFoundHandler) {
            self::$inNotFoundHandler = true;
            try {
                (self::$notFoundHandler)($text);
            } finally {
                self::$inNotFoundHandler = false;
            }
            self::exit(1);
        }
        $text ??= "The requested URL was not found on this server.";
        $text = self::h($text);

        echo <<<__HTML__
            <!DOCTYPE html>
            <html>
            <head>
                <title>Not Found</title>
            </head>
            <body>
                <h1>Not Found</h1>
                <p>$text</p>
            </body>
            </html>
            __HTML__;
        self::exit(1);
    }

    /**
     * Prints a message and exits with status 1 if the array is empty, so shell
     * scripts and cron jobs see the failure.
     *
     * SECURITY: The message is intentionally HTML-encoded: it goes straight to the browser, and
     * messages often interpolate user input (e.g. ->orDie("No results for '$keyword'")). The only cost
     * is encoded entities in CLI output, which is cosmetic.
     *
     * @param string $text Plain-text message; HTML-encoded automatically before output.
     * @return static Returns $this for method chaining if not empty, exits if empty
     */
    public function orDie(string $text): static
    {
        if (empty($this->data)) {
            echo self::h($text); // SECURITY: intentional encode, do not remove (see docblock)
            self::exit(1);
        }
        return $this;
    }

    /**
     * Throws RuntimeException if the array is empty
     *
     * The message is plain text, the same as any exception message. Code that shows it in a
     * page encodes it there:
     *
     *     $rows->orThrow("No results for '$keyword'");
     *     echo htmlspecialchars($e->getMessage());  // in the catch block that prints it
     *
     * @param string $text Plain-text message, passed to the exception unchanged
     * @return static Returns $this for method chaining if not empty
     * @throws RuntimeException If array is empty
     */
    public function orThrow(string $text): static
    {
        if (empty($this->data)) {
            throw new RuntimeException($text);
        }
        return $this;
    }

    /**
     * Redirects to a URL if the array is empty
     *
     * Uses a simple Location header redirect (temporary HTTP 302 redirect).
     * If headers have already been sent, throws immediately - even when the
     * array is not empty - so a misplaced call fails on every request, not
     * just when a result happens to be empty.
     *
     * SECURITY: The URL goes to the Location header as-is. Pass a fixed or
     * validated URL, not user input, or you create an open redirect.
     *
     * @param string $url The URL to redirect to if array is empty
     * @return static Returns $this for method chaining if not empty, redirects if empty
     * @throws RuntimeException If headers have already been sent
     */
    public function orRedirect(string $url): static
    {
        // Check early so developers find out immediately, not only when count === 0
        if (headers_sent($file, $line)) {
            throw new RuntimeException("orRedirect(): headers already sent in " . basename($file) . " on line $line");
        }

        if (empty($this->data)) {
            http_response_code(302);
            header("Location: $url");
            self::exit();
        }
        return $this;
    }

    /**
     * Assert that array has no nested arrays.
     *
     * @throws InvalidArgumentException If the array is nested.
     */
    private function assertFlatArray(): void
    {
        if ($this->isNested()) {
            $function = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'];
            $error    = "$function(): Expected a flat array, but got a nested array";
            throw new InvalidArgumentException($error);
        }
    }

    /**
     * Returns the rows (elements that are arrays) as plain arrays, keys preserved,
     * ignoring scalar and null elements. Row-only methods iterate this, so their
     * loops don't need per-row is_array() checks. Empty arrays return empty, so
     * empty result sets flow through row-only methods without error.
     *
     * A non-empty array with no rows is a flat array: throws, naming the
     * public method that called this (one stack frame up), since calling a
     * row-only method on a flat array is almost always a mistake.
     *
     * @return array The rows as plain arrays, keys preserved.
     * @throws InvalidArgumentException If a non-empty array has no rows.
     */
    private function rows(): array
    {
        // Construction and writes maintain rowsOnly, so result sets pass in O(1)
        if ($this->rowsOnly) {
            return $this->toArray();
        }

        // rowsOnly false means a scalar was stored at some point, but an unset may
        // have removed it since, so scan to see what's really here
        $array = $this->toArray();
        $rows  = [];
        foreach ($array as $key => $value) {
            if (is_array($value)) {
                $rows[$key] = $value;
            }
        }

        // All rows: the flag was stale, fix it so the next call skips the scan.
        // A filtered result must leave it false - scalars are still in the data,
        // and the flag also gates SmartString wrapping in getIterator()
        if (count($rows) === count($array)) {
            $this->rowsOnly = true;
            return $array;
        }

        if ($rows === []) {
            $function = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'];
            throw new InvalidArgumentException("$function(): Expected a nested array, but got a flat array");
        }

        return $rows;
    }

    /**
     * Emits a PHP warning if $key is missing. Skips the check when the array is empty.
     * Key access only warns on rows inside a parent collection: row keys are column
     * names, so a miss there is almost always a typo. Everywhere else (lookup maps
     * from indexBy()/column(), standalone arrays) keys are data, a miss is a normal
     * no-match, and the access renders blank silently.
     *
     * @param string|int $key      The key to check for
     * @param bool       $isOffset True for key access ($array->key), false for method args (where, sortBy, etc.)
     */
    private function warnIfMissing(string|int $key, bool $isOffset = false): void
    {
        // Key access: only rows inside a parent collection warn (top-level and
        // derived collections have no parent)
        if ($isOffset && $this->parent === null) {
            return;
        }

        // For property access (offset) - check this array's own keys.
        // For nested method args (where, sortBy, etc.) - check the first row's keys.
        $target = $this;
        if (!$isOffset) {
            $firstKey = array_key_first($this->data);
            if ($firstKey === null || !$this->data[$firstKey] instanceof self) {
                return; // no first row to sample: empty array, or a flat array of values
            }
            $target = $this->data[$firstKey];
        }
        if (empty($target->data) || array_key_exists($key, $target->data)) {
            return;
        }
        $caller = self::getExternalCaller();

        // The first line names the key, so it's built for each copy: HTML-encoded for the echo, as is
        // for trigger_error(). No ' or " before the key: if the template is in the middle of a quoted
        // attribute, a quote here ends it and the key text becomes new attributes. Backticks are safe.
        $firstLine = fn(string $keyText): string => match (true) {
            !$isOffset      => "{$caller['function']}(): `$keyText` doesn't exist\n",
            $keyText === '' => "'' is undefined in {$caller['file']}:{$caller['line']}\n", // Show empty quotes for empty string keys
            default         => "$keyText is undefined in {$caller['file']}:{$caller['line']}\n",
        };
        $details = '';

        // Catch if user tried to call a method in a double-quoted string without braces
        if (is_string($key) && method_exists($this, $key)) { // Catch cases such as "Nums: $users->pluck('num')->implode(',')->value();" which are missing braces
            $details .= "\n" . 'In double-quoted strings, use "$var->property" for properties, but wrap methods in braces like "{$var->method()}"' . "\n";
        }
        if (!$isOffset) {
            $details .= self::occurredInFile(true);
        }

        // Emulate PHP warning: echo it, and hand it to any error handler the site has set.
        // SECURITY: the key can be user input (e.g. ->{$_GET['sort']}), so the echoed copy has it
        // HTML-encoded. Don't remove. The trigger_error() copy is plain text.
        echo "\nWarning: {$firstLine(self::h($key))}$details\n";             // Output with echo so PHP doesn't add the filename and line number of this function on the end
        @trigger_error($firstLine((string)$key) . $details, E_USER_WARNING); // The @ mutes PHP's own display and logging, so only a set_error_handler() sees this
    }

    /**
     * Handles SmartArray to string conversion attempts.
     *
     * Outputs a custom warning message instead of a fatal error when a SmartArray object is used in a string context.
     * The warning includes the file and line number of the conversion attempt and usage guidance.
     *
     * Note: A suppressed E_USER_WARNING error is triggered to activate any set_error_handler() logging handlers.
     *
     * @return string Always an empty string.
     */
    public function __toString(): string
    {
        $caller       = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[0];
        $inFileOnLine = sprintf("in %s on line %s", basename($caller['file']), $caller['line']); // basename: this echoes into the page, don't leak paths

        // output warning and trigger PHP warning (for logging)
        // PHP Error: Fatal error: Uncaught Error: Object of class Itools\SmartArray\SmartArray could not be converted to string in C:\path\file.php:27
        $className = self::stripNamespace(static::class);
        $warning   = "Can't convert $className to string $inFileOnLine.\n\n";
        $warning .= 'In double-quoted strings, use "$var->property" for properties, but wrap methods in braces like "{$var->method()}"' . "\n\n";
        $warning .= 'See SmartArray docs for more info';

        // output warning
        echo "\nWarning: $warning\n\n";           // Output with echo so PHP doesn't add the filename and line number of this function on the end
        @trigger_error($warning, E_USER_WARNING); // Trigger a PHP warning but hide output with @ so it will still get logged
        return "";
    }

    //endregion
    //region Internal Methods

    /**
     * Return a new SmartNull object with internal properties from the current SmartArray.
     *
     * `useSmartStrings` is added explicitly because `getInternalProperties()` omits it.
     * The omission is deliberate: SmartArray/SmartArrayHtml constructors throw if passed
     * a mismatched `useSmartStrings`, which is what makes cross-type construction
     * (`->asHtml()` / `->asRaw()`) safe. SmartNull doesn't enforce a type, so it needs
     * the flag to pick the right SmartArray class when `__call` delegates a method.
     * Without it, a SmartNull born from a SmartArrayHtml would silently fall back to a
     * plain SmartArray, dropping the HTML-encoded return type.
     */
    protected function newSmartNull(): SmartNull
    {
        return new SmartNull([...$this->getInternalProperties(), 'useSmartStrings' => $this->useSmartStrings]);
    }

    /**
     * Check if array contains ANY nested arrays.  Does not check if all values are arrays, only if any are.
     */
    private function isNested(): bool
    {
        // hasRows false means no row was ever stored, so skip the scan (flat arrays
        // call this from implode()/sort() in render loops, where the scan adds up)
        if (!$this->hasRows) {
            return false;
        }
        foreach ($this->data as $value) {
            if ($value instanceof self) {
                return true;
            }
        }

        // No rows found, so the last one must have been unset - fix the flag so the
        // next call skips the scan
        $this->hasRows = false;
        return false;
    }

    /**
     * Returns an iterator over the elements, wrapping scalars in SmartString when enabled.
     * Nested SmartArrays are yielded as-is (not wrapped).
     */
    public function getIterator(): Iterator
    {
        // Raw mode and all-row sets need no wrapping, so iterate the data directly
        if (!$this->useSmartStrings || $this->rowsOnly) {
            return new ArrayIterator($this->data);
        }
        return $this->wrappingIterator();
    }

    /**
     * Returns an ArrayIterator with scalars and nulls wrapped in SmartString (HTML mode only).
     * Nested SmartArrays are kept as-is.
     *
     * Values are wrapped up front, not lazily: a full pass creates every SmartString either
     * way, ArrayIterator iterates ~1.6x faster than a generator resuming per element, and it
     * stays countable and rewindable like the other modes. The trade-off is that all the
     * wrappers exist at once and a loop that breaks early has still paid for the whole list,
     * which only matters for very large flat lists - not what this path serves in practice.
     */
    private function wrappingIterator(): Iterator
    {
        $wrapped = [];
        foreach ($this->data as $key => $value) {
            $wrapped[$key] = $value instanceof self ? $value : new SmartString($value);
        }
        return new ArrayIterator($wrapped);
    }

    /**
     * Returns serializable data for `json_encode()` via JsonSerializable.
     * Returns the raw internal array so nested SmartArrays serialize as plain arrays.
     *
     * Values are raw, not HTML-encoded, even for SmartArrayHtml: JSON is a data
     * format, and HTML encoding applies only when values are output as HTML.
     *
     * Substitutes malformed UTF-8 in keys and values with � (U+FFFD) so json_encode($smartArray)
     * returns valid JSON instead of false. Nested SmartArrays scrub themselves when json_encode()
     * descends into them. If substitution makes two keys identical, throws instead of silently
     * dropping a record.
     *
     * INF and NAN become null, as in SmartString and JavaScript's JSON.stringify(): JSON has no
     * way to write them, and json_encode() returns false for the whole array if it finds one.
     *
     * @return array The internal data array.
     * @throws RuntimeException If key substitution makes two keys identical
     */
    public function jsonSerialize(): array
    {
        // Scan first: clean data (the normal case) returns the internal array as-is,
        // no rebuild. Rebuilding only on dirt saves ~10% at any row count.
        $isClean = true;
        foreach ($this->data as $key => $value) {
            if ((is_string($key) && preg_match('//u', $key) !== 1) ||       // isMalformed: ~5x faster than mb_check_encoding()
                (is_string($value) && preg_match('//u', $value) !== 1) ||
                (is_float($value) && !is_finite($value))) {
                $isClean = false;
                break;
            }
        }
        if ($isClean) {
            return $this->data;
        }

        // Malformed UTF-8, INF or NAN found: rebuild, keeping key order
        $data = [];
        foreach ($this->data as $key => $value) {
            if (is_string($key) && preg_match('//u', $key) !== 1) {
                $key = json_decode(json_encode($key, JSON_INVALID_UTF8_SUBSTITUTE)); // json_encode's own U+FFFD substitution
            }
            if (is_string($value) && preg_match('//u', $value) !== 1) {
                $value = json_decode(json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE));
            }
            elseif (is_float($value) && !is_finite($value)) {
                $value = null;
            }
            if (array_key_exists($key, $data)) { // original keys were unique, so a repeat means substitution collapsed two keys
                throw new RuntimeException("jsonSerialize(): key `$key` appears twice after malformed UTF-8 bytes were replaced with \u{FFFD}, which would silently drop a record. Fix the key encoding before calling json_encode().");
            }
            $data[$key] = $value;
        }
        return $data;
    }


    //endregion
    //region Instance Properties

    /**
     * Internal properties for SmartArray behavior.
     * These are set on creation and passed to nested SmartArrays.
     */
    private bool $useSmartStrings = false;
    protected mixed $loadHandler = null;       // Handler for lazy-loading nested arrays
    protected array $mysqli = [];              // Metadata from last mysqli result
    private ?self $root = null;                // The root SmartArray

    /**
     * Returns an array of internal properties for passing to nested SmartArrays or type conversions.
     * Does NOT include useSmartStrings since child classes force their own values.
     *
     * asRaw()/asHtml() pass withPosition: true - the result is the same row in a
     * different mode, not a new derived array, so it keeps its place in the result set.
     *
     * Keep the base key list in sync with SmartNull::getInternalProperties(), or
     * SmartNull-spawned arrays silently lose the missing field.
     */
    protected function getInternalProperties(bool $withPosition = false): array
    {
        $properties = [
            'loadHandler' => $this->loadHandler,
            'mysqli'      => $this->mysqli,
            'root'        => $this->root,
        ];
        if ($withPosition) {
            $properties += [
                'parent'   => $this->parent,
                'position' => $this->position(),   // resolve now: the copy won't be in parent's data, so it can't resolve later
            ];
        }
        return $properties;
    }

    //endregion

}
