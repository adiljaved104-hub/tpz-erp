"""Local-only visual preview; explicitly whitelists files, never serves ERP secrets."""
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from urllib.parse import urlsplit

ROOT = Path(__file__).resolve().parents[3]
FILES = {
    '/': (Path(__file__).with_name('weather-header-preview.html'), 'text/html'),
    '/header-weather.js': (ROOT / 'resources/js/header-weather.js', 'text/javascript'),
    '/header-weather.css': (ROOT / 'resources/css/filament/admin/header-weather.css', 'text/css'),
}


class Preview(BaseHTTPRequestHandler):
    def do_GET(self):
        route = FILES.get(urlsplit(self.path).path)
        if route is None:
            self.send_error(404)
            return
        path, content_type = route
        data = path.read_bytes()
        self.send_response(200)
        self.send_header('Content-Type', content_type + '; charset=utf-8')
        self.send_header('Content-Length', str(len(data)))
        self.send_header('Cache-Control', 'no-store')
        self.send_header('X-Content-Type-Options', 'nosniff')
        self.end_headers()
        self.wfile.write(data)


if __name__ == '__main__':
    print('Sample weather preview only: http://127.0.0.1:8769', flush=True)
    HTTPServer(('127.0.0.1', 8769), Preview).serve_forever()
