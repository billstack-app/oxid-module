#!/usr/bin/env python3
"""CI only: a local HTTPS proxy that answers for https://media.billstack.app itself.

The test shop gets it through the environment variable https_proxy and trusts its certificate
through the PHP setting openssl.cafile, both for that one process. So the module's fixed address needs
no test switch, and the request log shows every connection the module tries to open.

Usage: media-server.py <port> <certificate> <key> <directory> <request log>

Any other host than media.billstack.app:443 is refused. Serves the files of <directory> (a missing
one is a 404 page) and three answers of its own:
  /redirect.jpg  302 to /redirect-target.jpg
  /endless.jpg   starts like a picture and does not stop before 128 MB, without a length
  /cut-off.jpg   announces more bytes than it sends
Request log: "CONNECT <host>:<port>" per connection, "GET <path>" per request, for /endless.jpg
also "SENT <path> <bytes>" when it ends.

This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
"""

import os
import ssl
import sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

HOST = 'media.billstack.app'
JPEG_START = b'\xff\xd8\xff\xe0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00'
CHUNK = bytes(65536)
ENDLESS_LIMIT = 128 * 1024 * 1024


class Handler(BaseHTTPRequestHandler):
    context = None
    directory = ''
    log_file = ''

    def do_CONNECT(self):
        self.note('CONNECT ' + self.path)
        if self.path != HOST + ':443':
            self.send_error(403)
            return
        self.connection.sendall(b'HTTP/1.1 200 Connection established\r\n\r\n')
        try:
            self.connection = self.context.wrap_socket(self.connection, server_side=True)
            self.rfile = self.connection.makefile('rb')
            self.wfile = self.connection.makefile('wb', 0)
            self.handle_one_request()
        except OSError:
            pass  # the module refused the certificate or stopped the transfer
        self.close_connection = True

    def finish(self):
        super().finish()
        self.connection.close()

    def do_GET(self):
        self.note('GET ' + self.path)
        if self.path == '/redirect.jpg':
            self.send_response(302)
            self.send_header('Location', 'https://' + HOST + '/redirect-target.jpg')
            self.send_header('Content-Length', '0')
            self.end_headers()
        elif self.path == '/endless.jpg':
            self.endless()
        elif self.path == '/cut-off.jpg':
            self.start(200, 'image/jpeg', 100000)
            self.connection.sendall(JPEG_START + CHUNK[:1000])
        else:
            self.file()

    def file(self):
        path = os.path.join(self.directory, os.path.basename(self.path))
        if os.path.isfile(path):
            with open(path, 'rb') as handle:
                body = handle.read()
            self.start(200, 'image/jpeg', len(body))
        else:
            body = b'<html><body>404 Not Found</body></html>'
            self.start(404, 'text/html', len(body))
        self.connection.sendall(body)

    def endless(self):
        self.start(200, 'image/jpeg', None)
        sent = 0
        try:
            self.connection.sendall(JPEG_START)
            while sent < ENDLESS_LIMIT:
                self.connection.sendall(CHUNK)
                sent += len(CHUNK)
        finally:
            self.note('SENT %s %d' % (self.path, sent))

    def start(self, status, content_type, length):
        self.send_response(status)
        self.send_header('Content-Type', content_type)
        if length is not None:
            self.send_header('Content-Length', str(length))
        self.end_headers()

    def note(self, line):
        with open(self.log_file, 'a', encoding='utf-8') as handle:
            handle.write(line + '\n')


def main():
    port, certificate, key, Handler.directory, Handler.log_file = sys.argv[1:6]
    Handler.context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    Handler.context.load_cert_chain(certificate, key)
    ThreadingHTTPServer(('127.0.0.1', int(port)), Handler).serve_forever()


if __name__ == '__main__':
    main()
