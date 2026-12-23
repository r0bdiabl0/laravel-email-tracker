<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Confirm unsubscribe</title>
</head>
<body>
    <h1>Confirm unsubscribe</h1>
    <p>Choose Unsubscribe to stop receiving these emails.</p>
    <form action="{{ $action }}" method="post">
        @if (request()->hasSession())
            @csrf
        @endif
        <button type="submit">Unsubscribe</button>
    </form>
</body>
</html>
