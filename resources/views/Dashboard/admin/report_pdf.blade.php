<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }}</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { font-size: 9px; color: #1e293b; }
        h1 { font-size: 16px; margin: 0 0 4px 0; color: #0f172a; }
        .sub { color: #64748b; margin: 0 0 2px 0; font-size: 10px; }
        .meta { color: #94a3b8; margin: 0 0 14px 0; font-size: 8px; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #dbeafe; color: #1e3a8a; text-align: left; padding: 6px 5px; font-size: 8.5px; border-bottom: 1px solid #93c5fd; }
        td { padding: 5px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        tr:nth-child(even) td { background: #f8fafc; }
        .empty { text-align: center; color: #94a3b8; padding: 20px; }
        .footer { margin-top: 12px; color: #94a3b8; font-size: 8px; }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>
    <p class="sub">{{ $subtitle }}</p>
    <p class="meta">Attendly &middot; Generated {{ $generatedAt }} &middot; {{ count($rows) }} rows</p>

    <table>
        <thead>
            <tr>
                @foreach($headings as $h)
                    <th>{{ $h }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>
                    @foreach($row as $cell)
                        <td>{{ $cell }}</td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td class="empty" colspan="{{ count($headings) }}">Tidak ada data pada periode ini.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="footer">Dokumen ini dibuat otomatis oleh sistem Attendly.</div>
</body>
</html>