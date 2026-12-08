# Transport-neutral push-to-awaitable iterable

A small PHP library for turning push-based asynchronous sources into an `await`-friendly `foreach` iterable. It provides generic buffering, iteration, and lifecycle handling; adapters remain responsible for subscribing to and releasing their own sources.

## Install

```sh
composer require wyrihaximus/react-transport-neutral-push-to-awaitable-iterator-foundation
```

## Usage

- `getIterator()` returns a one-shot generator for `foreach`. A second call throws `LogicException`.
- The pull API (`waitForNext()`, `take()`, `isFinished()`) lets adapters back an `Iterator` directly. `waitForNext()` blocks until a value reaches the buffer (`true`) or the iterable has ended (`false`). When the buffer is empty and `fail()` has run, `waitForNext()` throws the exception passed to `fail()` once.
- `dispose()`, `complete()`, and `fail()` run cleanup synchronously before returning. Adapters that need deferred cleanup should schedule it inside the cleanup callback.
- By default, `dispose()` and `__destruct()` discard cleanup exceptions and never throw. Use `withCleanupErrorHandler()` to receive them instead; exceptions thrown by that handler propagate to the caller.

## Contributing

Please see [`CONTRIBUTING.md`](CONTRIBUTING.md) for details.

## License

Copyright 2026 [Cees-Jan Kiewiet](http://wyrihaximus.net/)

<!-- vale proselint.CurlyQuotes = NO -->
<!-- vale write-good = NO -->
Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

<!-- vale neighbor.AllCapsProse = NO -->
THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
<!-- vale neighbor.AllCapsProse = yes -->
<!-- vale write-good = yes -->
<!-- vale proselint.CurlyQuotes = yes -->
