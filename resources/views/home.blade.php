<!doctype html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="referrer" content="no-referrer">
        <title>{{ config('app.name') }}</title>
        @vite('src/js/workspace.tsx', 'build')
    </head>
    <body>
        <div id="workspace-root">
            @if (empty($workspace))
                <main>
                    <h1>Hello, Fight Laravel Starter</h1>
                    <p>The Laravel full-stack foundation is running.</p>
                </main>
            @else
                <noscript>JavaScript is required to use the workspace.</noscript>
            @endif
        </div>
    </body>
</html>
