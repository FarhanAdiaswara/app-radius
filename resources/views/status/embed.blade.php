<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="pragma" content="no-cache">
    <title>Status - {{ $hotspotName }} - {{ $username }}</title>
    <style>
        html, body {
            font-family: 'Segoe UI', Helvetica, Arial, sans-serif;
            font-size: 12.5px;
            font-weight: 600;
            line-height: 22px;
            margin: 0;
            padding: 0;
            background: {{ $theme === 'transparent' ? 'transparent' : ($theme === 'dark' ? '#0f172a' : '#ffffff') }};
            color: {{ $theme === 'dark' ? '#f8fafc' : '#0f172a' }};
            text-align: right;
            white-space: nowrap;
            overflow: hidden;
        }
        #exp {
            padding: 0 2px;
        }
    </style>
</head>
<body>
    <div id="exp">{{ $expired }}</div>
</body>
</html>
