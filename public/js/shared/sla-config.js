/* =========================================================
   SLA & RESPONSE TIME CONFIGURATION MODULE
   Panic Button - Public Safety System
   - Configurable response threshold (default: 5 minutes)
   - Realtime sync via Firebase & localStorage fallback
   - Formatter & calculation helpers
========================================================= */

import { db2 } from "../firebase-config.js";
import {
    ref,
    onValue,
} from "https://www.gstatic.com/firebasejs/12.0.0/firebase-database.js";

const LOCAL_STORAGE_KEY = "panic_response_sla_minutes";
const DEFAULT_SLA_MINUTES = 5;

// In-memory cache
let currentSlaMinutes = DEFAULT_SLA_MINUTES;

// Initialize from localStorage first for instant readiness
try {
    const saved = localStorage.getItem(LOCAL_STORAGE_KEY);
    if (saved) {
        const parsed = parseInt(saved, 10);
        if ([1, 2, 3, 5, 10, 15, 30].includes(parsed)) {
            currentSlaMinutes = parsed;
        }
    }
} catch (e) {}

// Firebase listener for realtime SLA updates across all connected clients
try {
    const slaRef = ref(db2, "system_settings/response_sla");
    onValue(
        slaRef,
        (snapshot) => {
            const val = snapshot.val();
            if (val && [1, 3, 5, 10, 15, 30].includes(val.threshold_minutes)) {
                currentSlaMinutes = val.threshold_minutes;
                try {
                    localStorage.setItem(
                        LOCAL_STORAGE_KEY,
                        String(currentSlaMinutes),
                    );
                } catch (e) {}
                window.dispatchEvent(
                    new CustomEvent("panic-sla-changed", {
                        detail: { minutes: currentSlaMinutes },
                    }),
                );
            }
        },
        (err) => {
            console.warn("SLA config sync warning:", err);
        },
    );
} catch (e) {
    console.warn("Failed to attach SLA Firebase listener:", e);
}

/**
 * Mendapatkan batas waktu respons dalam menit (contoh: 5)
 */
export function getSlaThresholdMinutes() {
    return currentSlaMinutes;
}

/**
 * Mendapatkan batas waktu respons dalam milidetik (contoh: 300000)
 */
export function getSlaThresholdMs() {
    return currentSlaMinutes * 60 * 1000;
}

/**
 * Mengubah batas waktu respons dan menyinkronkan ke Firebase & localStorage
 */
export async function setSlaThresholdMinutes(minutes) {
    const parsed = parseInt(minutes, 10);
    if (![1, 3, 5, 10, 15, 30].includes(parsed)) return false;

    try {
        const response = await fetch(
            window.appUrls?.responseSlaUpdate || "/admin/settings/response-sla",
            {
                method: "PUT",
                headers: {
                    Accept: "application/json",
                    "Content-Type": "application/json",
                    "X-CSRF-TOKEN": window.csrfToken || "",
                },
                body: JSON.stringify({ threshold_minutes: parsed }),
            },
        );

        if (!response.ok) return false;

        currentSlaMinutes = parsed;
        try {
            localStorage.setItem(LOCAL_STORAGE_KEY, String(parsed));
        } catch (e) {}

        window.dispatchEvent(
            new CustomEvent("panic-sla-changed", {
                detail: { minutes: parsed },
            }),
        );
        return true;
    } catch (err) {
        console.warn("Gagal menyimpan SLA melalui server:", err);
        return false;
    }
}

/**
 * Format milidetik menjadi teks durasi ramah (contoh: "03m 15s" atau "45 detik")
 */
export function formatDuration(ms) {
    if (typeof ms !== "number" || isNaN(ms) || ms < 0) return "00m 00s";

    const totalSeconds = Math.floor(ms / 1000);
    const hours = Math.floor(totalSeconds / 3600);
    const minutes = Math.floor((totalSeconds % 3600) / 60);
    const seconds = totalSeconds % 60;

    if (hours > 0) {
        return `${hours}j ${String(minutes).padStart(2, "0")}m ${String(seconds).padStart(2, "0")}s`;
    }
    return `${String(minutes).padStart(2, "0")}m ${String(seconds).padStart(2, "0")}s`;
}

/**
 * Evaluasi status SLA untuk sebuah laporan
 * Mendukung berbagai kombinasi argumen:
 * - evaluateReportSla(reportTime, slaMinutes)
 * - evaluateReportSla(reportTime, status, handledAt, slaMinutes)
 * - evaluateReportSla(reportTime, { status, handledAt, slaMinutes })
 */
export function evaluateReportSla(reportTime, arg2, arg3, arg4) {
    let status = "menunggu";
    let handledAt = null;
    let slaMinutes = currentSlaMinutes;

    if (typeof arg2 === "number") {
        slaMinutes = arg2;
    } else if (typeof arg2 === "string") {
        status = arg2;
        if (typeof arg3 === "number") {
            handledAt = arg3;
        }
        if (typeof arg4 === "number") {
            slaMinutes = arg4;
        }
    } else if (arg2 && typeof arg2 === "object") {
        status = arg2.status || status;
        handledAt = arg2.handledAt || arg2.handled_at || handledAt;
        if (typeof arg2.slaMinutes === "number") {
            slaMinutes = arg2.slaMinutes;
        }
    }

    const now = Date.now();
    const ts =
        typeof reportTime === "number" && reportTime > 0 ? reportTime : now;
    const thresholdMs =
        (slaMinutes > 0 ? slaMinutes : currentSlaMinutes) * 60 * 1000;
    const warningMs = thresholdMs * 0.7; // Peringatan awal jika telah melewati 70% batas waktu

    const normStatus = String(status || "")
        .toLowerCase()
        .trim();
    const isHandled =
        normStatus === "diproses" ||
        normStatus === "proses" ||
        normStatus === "selesai" ||
        normStatus === "completed" ||
        normStatus === "done";

    let elapsedMs = 0;
    if (isHandled && handledAt && handledAt > 0) {
        elapsedMs = Math.max(0, handledAt - ts);
    } else {
        elapsedMs = Math.max(0, now - ts);
    }

    const elapsedSeconds = Math.floor(elapsedMs / 1000);
    const isOverdue = !isHandled && elapsedMs > thresholdMs;
    const isWarning = !isHandled && !isOverdue && elapsedMs >= warningMs;
    const overdueMs = isOverdue ? elapsedMs - thresholdMs : 0;
    const overdueSeconds = Math.floor(overdueMs / 1000);
    const slaMet = !isOverdue;

    return {
        elapsedMs,
        elapsedSeconds,
        isOverdue,
        isWarning,
        isHandled,
        slaMet,
        overdueMs,
        overdueSeconds,
        thresholdMs,
        thresholdMinutes: slaMinutes,
        durationText: formatDuration(elapsedMs),
        overdueText: isOverdue ? `+${formatDuration(overdueMs)}` : "",
    };
}
