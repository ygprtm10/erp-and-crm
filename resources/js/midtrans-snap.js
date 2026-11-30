/**
 * Global deterministic Midtrans Snap script loader and pop-up modal controller.
 * Keeps a single #midtrans-snap-script tag keyed by data-client-key and never exposes server secrets.
 */
const SNAP_SCRIPT_ID = 'midtrans-snap-script';
const SNAP_LOAD_TIMEOUT_MS = 15000;

let activeLoadPromise = null;
let activeClientKey = null;

/**
 * Forward UI error messages safely to the active Alpine/Livewire handler.
 */
const reportError = (callback, message) => {
    if (typeof callback === 'function') {
        callback(message);
    }
};

/**
 * Toggle UI loading state safely during script initialization.
 */
const reportLoading = (callback, isLoading) => {
    if (typeof callback === 'function') {
        callback(Boolean(isLoading));
    }
};

/**
 * Ensure snap.js is loaded exactly once for the target clientKey with timeout and error handling.
 */
const loadSnapScript = (snapJsUrl, clientKey) => {
    const existing = document.getElementById(SNAP_SCRIPT_ID);

    if (
        window.snap
        && typeof window.snap.pay === 'function'
        && (! existing || existing.getAttribute('data-client-key') === clientKey)
    ) {
        return Promise.resolve(window.snap);
    }

    if (existing && existing.getAttribute('data-client-key') !== clientKey) {
        existing.remove();
        activeLoadPromise = null;
        activeClientKey = null;
    }

    if (activeLoadPromise && activeClientKey === clientKey) {
        return activeLoadPromise;
    }

    activeClientKey = clientKey;
    activeLoadPromise = new Promise((resolve, reject) => {
        let settled = false;
        let script = document.getElementById(SNAP_SCRIPT_ID);

        if (! script) {
            script = document.createElement('script');
            script.id = SNAP_SCRIPT_ID;
            script.src = snapJsUrl;
            script.setAttribute('data-client-key', clientKey);
            document.head.appendChild(script);
        }

        const cleanup = () => {
            clearTimeout(timeoutId);
            script.removeEventListener('load', handleLoad);
            script.removeEventListener('error', handleError);
        };

        const handleLoad = () => {
            if (settled) {
                return;
            }
            settled = true;
            cleanup();

            if (window.snap && typeof window.snap.pay === 'function') {
                resolve(window.snap);
            } else {
                activeLoadPromise = null;
                reject(new Error('Midtrans Snap tidak tersedia setelah skrip dimuat. Silakan gunakan Buka Link Pembayaran.'));
            }
        };

        const handleError = () => {
            if (settled) {
                return;
            }
            settled = true;
            cleanup();
            activeLoadPromise = null;
            reject(new Error('Gagal memuat pop-up Midtrans Snap. Periksa koneksi internet atau nonaktifkan pemblokir skrip, lalu gunakan Buka Link Pembayaran.'));
        };

        const timeoutId = setTimeout(() => {
            if (settled) {
                return;
            }
            settled = true;
            cleanup();
            activeLoadPromise = null;
            reject(new Error('Waktu tunggu pemuatan pop-up Midtrans Snap habis. Silakan gunakan Buka Link Pembayaran.'));
        }, SNAP_LOAD_TIMEOUT_MS);

        script.addEventListener('load', handleLoad, { once: true });
        script.addEventListener('error', handleError, { once: true });

        if (window.snap && typeof window.snap.pay === 'function') {
            handleLoad();
        }
    });

    return activeLoadPromise;
};

if (typeof window !== 'undefined' && ! window.erpMidtransSnap) {
    window.erpMidtransSnap = {
        /**
         * Open the Midtrans Snap pop-up deterministically with pre-validation, clean state reset, and explicit UI errors.
         */
        async open({
            snapToken = '',
            clientKey = '',
            snapJsUrl = '',
            paymentUrl = '',
            onSuccess = null,
            onPending = null,
            onError = null,
            onClose = null,
            onErrorMessage = null,
            onLoadingChange = null,
        } = {}) {
            const token = String(snapToken || '').trim();
            const key = String(clientKey || '').trim();
            const scriptUrl = String(snapJsUrl || '').trim();
            const fallbackHint = String(paymentUrl || '').trim() !== ''
                ? ' Gunakan tombol Buka Link Pembayaran.'
                : '';

            if (! token) {
                reportError(onErrorMessage, `Token pembayaran Midtrans Snap tidak ditemukan.${fallbackHint}`);

                return false;
            }

            if (! key || ! scriptUrl) {
                reportError(onErrorMessage, `Konfigurasi Midtrans Client Key atau URL Snap belum lengkap.${fallbackHint}`);

                return false;
            }

            reportError(onErrorMessage, null);
            reportLoading(onLoadingChange, true);

            try {
                const snap = await loadSnapScript(scriptUrl, key);
                reportLoading(onLoadingChange, false);

                try {
                    if (typeof snap.hide === 'function') {
                        snap.hide();
                    }
                } catch (_) {
                    // Ignore hide failures when no prior Snap overlay is active.
                }

                try {
                    snap.pay(token, {
                        onSuccess: (result) => {
                            if (typeof onSuccess === 'function') {
                                onSuccess(result);
                            }
                        },
                        onPending: (result) => {
                            if (typeof onPending === 'function') {
                                onPending(result);
                            }
                        },
                        onError: (result) => {
                            if (typeof onError === 'function') {
                                onError(result);
                            }
                        },
                        onClose: () => {
                            if (typeof onClose === 'function') {
                                onClose();
                            }
                        },
                    });

                    return true;
                } catch (payError) {
                    const message = payError?.message || 'Gagal membuka jendela Midtrans Snap.';
                    reportError(onErrorMessage, `${message}${fallbackHint}`);

                    return false;
                }
            } catch (loadError) {
                reportLoading(onLoadingChange, false);
                reportError(onErrorMessage, loadError?.message || `Gagal memuat pop-up Midtrans Snap.${fallbackHint}`);

                return false;
            }
        },
    };
}

