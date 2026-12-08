#!/bin/bash
# Generate self-signed SSL certificates for development/testing
# Production: use proper certificates from Let's Encrypt or other CA

SSL_DIR="docker/nginx/ssl"
mkdir -p "$SSL_DIR"

# Generate private key
openssl genrsa -out "$SSL_DIR/key.pem" 2048

# Generate certificate
openssl req -new -x509 -key "$SSL_DIR/key.pem" -out "$SSL_DIR/cert.pem" -days 365 \
  -subj "/C=RU/ST=Moscow/L=Moscow/O=Company/CN=localhost"

echo "SSL certificates generated in $SSL_DIR/"
echo "Certificates are self-signed for development only."
echo "For production, replace with certificates from a trusted CA."
