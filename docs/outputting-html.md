<!-- Example output like &apos; includes a zero-width space (U+200B) after the "&" so PHPStorm's Markdown preview displays it correctly instead of decoding it. -->

# Outputting HTML

Fields HTML-encode themselves on output. This page covers how that works
and the deliberate ways around it.

Contents:

- [How Auto-Encoding Works](#how-auto-encoding-works)
- [Where Encoding Ends](#where-encoding-ends)
- [Trusted HTML: rawHtml()](#trusted-html-rawhtml)
- [Passing Data to JavaScript: jsonEncode()](#passing-data-to-javascript-jsonencode)
- [Loop Layout: isFirst(), isLast(), position()](#loop-layout-isfirst-islast-position)
- [Keys Are Never Encoded](#keys-are-never-encoded)

## How Auto-Encoding Works

A field holds your original value, exactly as it came from the database,
and produces the HTML-encoded version only at the moment you output it.
That means what you display is safe, the original is still there when you
need it with `value()`, and no time is spent encoding fields you never show:

```php
use Itools\SmartArray\SmartArrayHtml;

$article = SmartArrayHtml::new(['title' => 'Tips & Tricks']);

echo $article->title;           // Tips &​amp; Tricks
echo $article->title->value();  // Tips & Tricks (the original value, for logic)
```

That covers every string context, so there's no encoding call to remember
and no way to forget one. The rest of this page is about the places where
you want something other than the default.

## Where Encoding Ends

HTML encoding makes values safe as HTML text and inside quoted attribute
values. A few contexts need more than encoding:

- **User-supplied link URLs**: encoding doesn't stop a stored
  `javascript:alert(1)` from running as an href; check the scheme before
  outputting a URL that came from user input.
- **Inside `<script>` blocks**: use
  [`jsonEncode()`](#passing-data-to-javascript-jsonencode) to pass a field
  or a whole collection to JavaScript; encoded text is not valid JS.
- **URL query strings**: use `urlEncode()` so `&` and `=` inside values
  don't split parameters.

## Trusted HTML: rawHtml()

Some fields hold real HTML that's meant to render, most often WYSIWYG
editor content. Encoding would show the tags as text, so output those
fields with `rawHtml()`:

```php
$article = SmartArrayHtml::new(['body' => '<p>Use <b>bold</b> for emphasis.</p>']);

echo $article->body;             // &​lt;p&​gt;Use &​lt;b&​gt;bold&​lt;/b&​gt; for emphasis.&​lt;/p&​gt;
echo $article->body->rawHtml();  // <p>Use <b>bold</b> for emphasis.</p>
```

Use it for content you trust, like your own CMS's editor fields; visitor
input stays on the default encoded path.

More output helpers for single fields (`nl2br()`, `appendHtml()`,
`wrapHtml()`, `urlEncode()`, `jsonEncode()`) are on SmartString's
[Encoding and HTML](https://github.com/interactivetools-com/SmartString/blob/main/docs/encoding-and-html.md)
page.

## Passing Data to JavaScript: jsonEncode()

`jsonEncode()` returns a whole collection as JSON that's safe to print
inside a `<script>` block:

```php
$cities = SmartArrayHtml::new([
    ['num' => 7, 'name' => 'Vancouver', 'province' => 'BC', 'active' => 1],
    ['num' => 5, 'name' => 'Victoria',  'province' => 'BC', 'active' => 0],
    ['num' => 3, 'name' => 'Montréal',  'province' => 'QC', 'active' => 1],
]);

echo "<script>let names = {$cities->column('name')->jsonEncode()};</script>";
// <script>let names = ["Vancouver","Victoria","Montr\u00e9al"];</script>
```

JavaScript reads `\u00e9` as é, so the name still displays as Montréal.

The keys decide whether you get a JSON array or an object, the same as with
PHP's `json_encode()`. Keys that run 0, 1, 2 with no gaps give an array, and
anything else gives an object. Removing values leaves gaps in the keys, so
chain `values()` to renumber them:

```php
$provinces = $cities->column('province')->unique();

echo $provinces->jsonEncode();            // {"0":"BC","2":"QC"} (an object, because key 1 is gone)
echo $provinces->values()->jsonEncode();  // ["BC","QC"]
```

The same applies to `where()`, `whereNot()`, `whereInList()`, and `filter()`.
Add `values()` even when the output already looks right: removing only the
last rows leaves no gap, so the same code can give an array one day and an
object the next. A chain that ends in `column()`, `sort()`, or `sortBy()`
doesn't need it, because those renumber.

These chains cover most pages. Add `->jsonEncode()` to the end of each one.

| You want              | Chain                                    | JSON                                 |
|-----------------------|------------------------------------------|--------------------------------------|
| A list of values      | `->column('name')`                       | `["Vancouver","Victoria",…]`         |
| Unique values, sorted | `->column('province')->unique()->sort()` | `["BC","QC"]`                        |
| Matching rows         | `->where('active', 1)->values()`         | `[{"num":7,…},{"num":3,…}]`          |
| Matching rows, sorted | `->where('active', 1)->sortBy('name')`   | `[{"num":3,…},{"num":7,…}]`          |
| Names by ID           | `->column('name', 'num')`                | `{"7":"Vancouver","5":"Victoria",…}` |
| Rows by province      | `->groupBy('province')`                  | `{"BC":[{…},{…}],"QC":[{…}]}`        |
| One row               | `->first()`                              | `{"num":7,"name":"Vancouver",…}`     |

JavaScript loops number keys from lowest to highest, so when the order
matters, send rows instead of names by ID.

Visitors can read everything you print in the page source, so use `map()` to
send only the fields the script needs:

```php
$options = $cities->map(fn($c) => ['id' => $c['num'], 'text' => $c['name']]);

echo "<script>let options = {$options->jsonEncode()};</script>";
// <script>let options = [{"id":7,"text":"Vancouver"},{"id":5,"text":"Victoria"},{"id":3,"text":"Montr\u00e9al"}];</script>
```

## Loop Layout: isFirst(), isLast(), position()

Every row knows where it sits in its collection, which handles the layout
decisions inside loops: separators between items, wrappers around the
whole list, special treatment for the first few rows.

| Method       | Returns                              |
|--------------|--------------------------------------|
| `isFirst()`  | true for the first row               |
| `isLast()`   | true for the last row                |
| `position()` | the row's position, counting from 1  |

Separators go after every row except the last:

```php
$tags = SmartArrayHtml::new([['name' => 'PHP'], ['name' => 'MySQL'], ['name' => 'Tutorials']]);

foreach ($tags as $tag) {
    echo $tag->name;
    if (!$tag->isLast()) {
        echo ', ';
    }
}
// PHP, MySQL, Tutorials
```

And `position()` singles out rows by rank, like featuring the newest
articles in a list:

```php
$articles = SmartArrayHtml::new([
    ['title' => 'Fall Fair Sept 20-21'],
    ['title' => 'New Trail Maps'],
    ['title' => 'Road Closures on Main St'],
    ['title' => 'Library Summer Hours'],
]);

foreach ($articles as $article) {
    $class = $article->position() <= 3 ? 'featured' : 'normal';
    echo "<li class='$class'>$article->title</li>\n";
}
// <li class='featured'>Fall Fair Sept 20-21</li>
// <li class='featured'>New Trail Maps</li>
// <li class='featured'>Road Closures on Main St</li>
// <li class='normal'>Library Summer Hours</li>
```

## Keys Are Never Encoded

Auto-encoding covers values, not keys: `foreach` hands keys back as plain
values, so they stay usable for lookups and comparisons. That matters when
the keys came from user data, like grouping by a user-entered field and
echoing the group names:

```php
$users = SmartArrayHtml::new([
    ['name' => 'Jean', 'city' => "St. John's"],
    ['name' => 'Tom',  'city' => 'Ottawa'],
]);

$usersByCity = $users->groupBy('city');

// WRONG - foreach keys are plain values, so user-entered text lands in the page unencoded
foreach ($usersByCity as $city => $residents) {
    echo "<option>$city</option>\n";  // <option>St. John's</option>
}

// RIGHT - keys() hands the keys back as fields, so they encode like any other value
foreach ($usersByCity->keys() as $city) {
    echo "<option>$city</option>\n";  // <option>St. John&​apos;s</option>
}
```

---

[← Documentation Index](README.md) | [Next: Filtering and Sorting →](filtering-and-sorting.md)
