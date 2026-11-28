/**
 * WebAuthn Helper for Windows Hello Biometric Integration
 *
 * This module provides functions to register and authenticate users using
 * Windows Hello fingerprint (or other biometric) authentication via the
 * Web Authentication API.
 */

const WebAuthnHelper = {
    /**
     * Check if WebAuthn is supported in the current browser
     */
    isSupported() {
        return window.PublicKeyCredential !== undefined && navigator.credentials !== undefined;
    },

    /**
     * Check if platform authenticator (Windows Hello) is available
     */
    async isPlatformAuthenticatorAvailable() {
        if (!this.isSupported()) {
            return false;
        }

        try {
            return await PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable();
        } catch (error) {
            console.error('Error checking authenticator:', error);
            return false;
        }
    },

    /**
     * Register a new credential (enrollment)
     *
     * @param {Object} options
     * @param {string} options.userId - Unique user identifier
     * @param {string} options.userName - User's name/email
     * @param {string} options.displayName - User's display name
     * @param {string} options.challenge - Server-generated challenge (base64url)
     * @returns {Promise<Object>} Credential data
     */
    async register({ userId, userName, displayName, challenge }) {
        if (!this.isSupported()) {
            throw new Error('WebAuthn is not supported in this browser');
        }

        // Convert challenge to Uint8Array
        const challengeBuffer = this.base64urlToBuffer(challenge);
        const userIdBuffer = this.stringToBuffer(userId);

        // Relying Party (RP) configuration
        // For localhost, omit 'id' to let the browser use default
        const rpConfig = {
            name:
                window.location.hostname === 'localhost'
                    ? 'GymSaaS Dev'
                    : document.title || window.location.hostname,
        };

        // Only set RP ID if not localhost (WebAuthn requires valid domain for RP ID)
        if (window.location.hostname !== 'localhost') {
            rpConfig.id = window.location.hostname;
        }

        const publicKeyCredentialCreationOptions = {
            challenge: challengeBuffer,
            rp: rpConfig,
            user: {
                id: userIdBuffer,
                name: userName,
                displayName: displayName,
            },
            pubKeyCredParams: [
                { alg: -7, type: 'public-key' }, // ES256
                { alg: -257, type: 'public-key' }, // RS256
            ],
            authenticatorSelection: {
                authenticatorAttachment: 'platform', // Windows Hello / platform authenticator
                requireResidentKey: false, // Don't require resident key for better compatibility
                residentKey: 'preferred', // Prefer resident key when available
                userVerification: 'required', // Biometric/PIN required
            },
            timeout: 120000, // 2 minutes for enrollment (user needs time to interact with Windows Hello)
            attestation: 'none', // 'none' for privacy, 'direct' if you need attestation data
        };

        try {
            const credential = await navigator.credentials.create({
                publicKey: publicKeyCredentialCreationOptions,
            });

            return this.credentialToJSON(credential);
        } catch (error) {
            console.error('Registration error:', error);
            throw new Error(this.getErrorMessage(error));
        }
    },

    /**
     * Authenticate with existing credential
     *
     * @param {Object} options
     * @param {string} options.challenge - Server-generated challenge (base64url)
     * @param {string[]} options.allowCredentials - Array of credential IDs (base64url)
     * @param {number} options.timeout - Optional timeout in milliseconds (default: 60000)
     * @returns {Promise<Object>} Authentication data
     */
    async authenticate({ challenge, allowCredentials = [], timeout = 60000 }) {
        if (!this.isSupported()) {
            throw new Error('WebAuthn is not supported in this browser');
        }

        const challengeBuffer = this.base64urlToBuffer(challenge);

        const allowCredentialsList = allowCredentials.map((id) => ({
            type: 'public-key',
            id: this.base64urlToBuffer(id),
        }));

        const publicKeyCredentialRequestOptions = {
            challenge: challengeBuffer,
            allowCredentials: allowCredentialsList,
            userVerification: 'required',
            timeout: timeout, // Configurable timeout for authentication
        };

        try {
            const assertion = await navigator.credentials.get({
                publicKey: publicKeyCredentialRequestOptions,
            });

            return this.assertionToJSON(assertion);
        } catch (error) {
            console.error('Authentication error:', error);
            throw new Error(this.getErrorMessage(error));
        }
    },

    /**
     * Convert credential to JSON-serializable object
     */
    credentialToJSON(credential) {
        return {
            id: credential.id,
            rawId: this.bufferToBase64url(credential.rawId),
            type: credential.type,
            response: {
                clientDataJSON: this.bufferToBase64url(credential.response.clientDataJSON),
                attestationObject: this.bufferToBase64url(credential.response.attestationObject),
            },
        };
    },

    /**
     * Convert assertion to JSON-serializable object
     */
    assertionToJSON(assertion) {
        return {
            id: assertion.id,
            rawId: this.bufferToBase64url(assertion.rawId),
            type: assertion.type,
            response: {
                clientDataJSON: this.bufferToBase64url(assertion.response.clientDataJSON),
                authenticatorData: this.bufferToBase64url(assertion.response.authenticatorData),
                signature: this.bufferToBase64url(assertion.response.signature),
                userHandle: assertion.response.userHandle
                    ? this.bufferToBase64url(assertion.response.userHandle)
                    : null,
            },
        };
    },

    /**
     * Utility: Convert base64url string to ArrayBuffer
     */
    base64urlToBuffer(base64url) {
        const base64 = base64url.replace(/-/g, '+').replace(/_/g, '/');
        const padded = base64.padEnd(base64.length + ((4 - (base64.length % 4)) % 4), '=');
        const binary = atob(padded);
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i++) {
            bytes[i] = binary.charCodeAt(i);
        }
        return bytes.buffer;
    },

    /**
     * Utility: Convert ArrayBuffer to base64url string
     */
    bufferToBase64url(buffer) {
        const bytes = new Uint8Array(buffer);
        let binary = '';
        for (let i = 0; i < bytes.length; i++) {
            binary += String.fromCharCode(bytes[i]);
        }
        return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=/g, '');
    },

    /**
     * Utility: Convert string to ArrayBuffer
     */
    stringToBuffer(str) {
        return new TextEncoder().encode(str).buffer;
    },

    /**
     * Get user-friendly error message
     */
    getErrorMessage(error) {
        if (error.name === 'NotAllowedError') {
            return 'Authentication was cancelled or timed out';
        } else if (error.name === 'InvalidStateError') {
            return 'This device is already registered';
        } else if (error.name === 'NotSupportedError') {
            return 'Your device does not support biometric authentication';
        } else if (error.name === 'SecurityError') {
            return 'Security error: Please ensure you are using HTTPS';
        } else {
            return error.message || 'Authentication failed';
        }
    },
};

// Expose for Blade inline scripts (and allow importing in other modules)
globalThis.WebAuthnHelper = WebAuthnHelper;
export default WebAuthnHelper;
