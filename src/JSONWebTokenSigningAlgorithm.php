<?php

declare(strict_types=1);

namespace Sabatier\Service;

/**
 * Signing algorithms for JSON Web Tokens (JWTs).
 */
enum JSONWebTokenSigningAlgorithm: string
{
    /** HMAC with SHA-256 over a shared secret, the framework's default. */
    case hs256 = "HS256";
    /** HMAC with SHA-384 over a shared secret; the framework registers no strategy for it. */
    case hs384 = "HS384";
    /** HMAC with SHA-512 over a shared secret; the framework registers no strategy for it. */
    case hs512 = "HS512";
    /** RSASSA-PKCS1-v1_5 with SHA-256 over an RSA key pair. */
    case rs256 = "RS256";
    /** RSASSA-PKCS1-v1_5 with SHA-384 over an RSA key pair; the framework registers no strategy for it. */
    case rs384 = "RS384";
    /** RSASSA-PKCS1-v1_5 with SHA-512 over an RSA key pair; the framework registers no strategy for it. */
    case rs512 = "RS512";
    /** ECDSA with P-256 and SHA-256; the framework registers no strategy for it. */
    case es256 = "ES256";
    /** ECDSA with P-384 and SHA-384; the framework registers no strategy for it. */
    case es384 = "ES384";
    /** ECDSA with P-521 and SHA-512; the framework registers no strategy for it. */
    case es512 = "ES512";
    /** RSASSA-PSS with SHA-256 over an RSA key pair; the framework registers no strategy for it. */
    case ps256 = "PS256";
    /** RSASSA-PSS with SHA-384 over an RSA key pair; the framework registers no strategy for it. */
    case ps384 = "PS384";
    /** RSASSA-PSS with SHA-512 over an RSA key pair; the framework registers no strategy for it. */
    case ps512 = "PS512";
    /** ML-DSA-44 (FIPS 204), a post-quantum signature at NIST security category 2; requires OpenSSL 3.5 or later. */
    case mlDSA44 = "ML-DSA-44";
    /** ML-DSA-65 (FIPS 204), a post-quantum signature at NIST security category 3; requires OpenSSL 3.5 or later. */
    case mlDSA65 = "ML-DSA-65";
    /** ML-DSA-87 (FIPS 204), a post-quantum signature at NIST security category 5; requires OpenSSL 3.5 or later. */
    case mlDSA87 = "ML-DSA-87";
    /** An unsecured token with no signature; the framework registers no strategy for it. */
    case none = "none";
}
