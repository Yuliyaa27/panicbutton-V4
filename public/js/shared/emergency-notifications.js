/* =====================================================
   REALTIME EMERGENCY NOTIFICATIONS SYSTEM (ADMIN & PETUGAS)
   - Realtime listeners for DB1 (Perumahan) & DB2 (Public / IoT)
   - 12 Seconds Auto-close with Progress Bar & Hover Pause
   - Close Button, Sound Alert & Persistent across all pages
===================================================== */

import { db1, db2 } from "../firebase-config.js";
import {
    ref,
    onValue,
    get,
    query,
    limitToLast
} from "https://www.gstatic.com/firebasejs/12.0.0/firebase-database.js";
import {
    getSlaThresholdMinutes,
    evaluateReportSla
} from "./sla-config.js";
import { maskLocation } from "./location-privacy.js";

(function () {
    // 1. Verify Role: Only Admin and Petugas should receive these alerts
    const currentUser = window.currentUser || {};
    const role = (currentUser.role || "").toLowerCase().trim() ||
        (window.location.pathname.includes("/petugas") ? "petugas" :
        (window.location.pathname.includes("/dashboard") || window.location.pathname.includes("/perumahan") || window.location.pathname.includes("/manajemen") || window.location.pathname.includes("/iot") || window.location.pathname.includes("/recap-public") || window.location.pathname.includes("/quick-message") || window.location.pathname.includes("/statistik") || window.location.pathname.includes("/profil") ? "admin" : ""));

    if (role !== "admin" && role !== "petugas") {
        return;
    }

    // 2. Initialize Container
    let container = document.getElementById("emergencyToastContainer");
    if (!container) {
        container = document.createElement("div");
        container.id = "emergencyToastContainer";
        document.body.appendChild(container);
    }

    // 3. Audio Chime Synthesizer using Web Audio API
    let audioCtx = null;
    function playEmergencyChime() {
        try {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (!AudioContextClass) return;
            if (!audioCtx) {
                audioCtx = new AudioContextClass();
            }
            if (audioCtx.state === "suspended") {
                audioCtx.resume();
            }

            const now = audioCtx.currentTime;

            // Tone 1
            const osc1 = audioCtx.createOscillator();
            const gain1 = audioCtx.createGain();
            osc1.type = "sine";
            osc1.frequency.setValueAtTime(880, now); // A5
            gain1.gain.setValueAtTime(0.18, now);
            gain1.gain.exponentialRampToValueAtTime(0.001, now + 0.22);
            osc1.connect(gain1);
            gain1.connect(audioCtx.destination);
            osc1.start(now);
            osc1.stop(now + 0.22);

            // Tone 2 (higher, urgent)
            const osc2 = audioCtx.createOscillator();
            const gain2 = audioCtx.createGain();
            osc2.type = "sine";
            osc2.frequency.setValueAtTime(1174.66, now + 0.18); // D6
            gain2.gain.setValueAtTime(0.22, now + 0.18);
            gain2.gain.exponentialRampToValueAtTime(0.001, now + 0.55);
            osc2.connect(gain2);
            gain2.connect(audioCtx.destination);
            osc2.start(now + 0.18);
            osc2.stop(now + 0.55);
        } catch (e) {
            console.warn("Audio chime error:", e);
        }
    }

    // Sirene elektronik naik-turun selama 10 detik
    function playOverdueEscalationChime() {
        try {
            const AudioContextClass =
                window.AudioContext || window.webkitAudioContext;

            if (!AudioContextClass) return;

            if (!audioCtx) {
                audioCtx = new AudioContextClass();
            }

            const startSiren = () => {
                const now = audioCtx.currentTime + 0.03;
                const duration = 10;
                const osc = audioCtx.createOscillator();
                const gain = audioCtx.createGain();

                const lowFrequency = 650;
                const highFrequency = 1050;
                const sweepDuration = 1;
                const volume = 0.24;

                // Suara sirene elektronik
                osc.type = "sawtooth";
                osc.frequency.setValueAtTime(lowFrequency, now);

                // Nada naik dan turun secara bergantian
                for (
                    let elapsed = sweepDuration;
                    elapsed < duration;
                    elapsed += sweepDuration
                ) {
                    const targetFrequency =
                        elapsed % 2 === 1
                            ? highFrequency
                            : lowFrequency;

                    osc.frequency.linearRampToValueAtTime(
                        targetFrequency,
                        now + elapsed
                    );
                }

                osc.frequency.linearRampToValueAtTime(
                    lowFrequency,
                    now + duration
                );

                // Pengaturan volume
                gain.gain.setValueAtTime(0.001, now);
                gain.gain.linearRampToValueAtTime(
                    volume,
                    now + 0.15
                );
                gain.gain.setValueAtTime(
                    volume,
                    now + duration - 0.2
                );
                gain.gain.linearRampToValueAtTime(
                    0.001,
                    now + duration
                );

                osc.connect(gain);
                gain.connect(audioCtx.destination);

                osc.start(now);
                osc.stop(now + duration);
            };

            if (audioCtx.state === "suspended") {
                audioCtx.resume()
                    .then(startSiren)
                    .catch((error) => {
                        console.warn("Audio resume error:", error);
                    });
            } else {
                startSiren();
            }
        } catch (error) {
            console.warn("Overdue siren error:", error);
        }
    }

    // 4. Session Storage & Deduplication Management
    const STORAGE_KEY = "panic_seen_alerts_ids";
    const OVERDUE_REMINDER_STORAGE_KEY = "panic_overdue_reminder_last_sent_at";
    const OVERDUE_REMINDER_INTERVAL_MS = 5 * 60 * 1000;
    const UNHANDLED_24H_STORAGE_KEY = "panic_seen_unhandled_24h_alert_ids";

    function getSeenAlertIds() {
        try {
            const raw = sessionStorage.getItem(STORAGE_KEY);
            return raw ? new Set(JSON.parse(raw)) : new Set();
        } catch (e) {
            return new Set();
        }
    }

    function markAlertAsSeen(id) {
        try {
            const seen = getSeenAlertIds();
            seen.add(id);
            const arr = Array.from(seen).slice(-200);
            sessionStorage.setItem(STORAGE_KEY, JSON.stringify(arr));
        } catch (e) { }
    }

    function getOverdueReminderTimes() {
        try {
            const raw = localStorage.getItem(OVERDUE_REMINDER_STORAGE_KEY);
            if (!raw) return new Map();

            const stored = JSON.parse(raw);
            if (!stored || typeof stored !== "object" || Array.isArray(stored)) {
                return new Map();
            }

            return new Map(
                Object.entries(stored).filter(
                    ([, timestamp]) =>
                        typeof timestamp === "number" &&
                        Number.isFinite(timestamp) &&
                        timestamp > 0,
                ),
            );
        } catch (e) {
            console.warn("Gagal membaca waktu pengingat SLA terakhir.", e);
            return new Map();
        }
    }

    function markOverdueReminderSent(id, timestamp) {
        try {
            overdueReminderTimes.delete(id);
            overdueReminderTimes.set(id, timestamp);
            while (overdueReminderTimes.size > 200) {
                overdueReminderTimes.delete(overdueReminderTimes.keys().next().value);
            }

            const stored = {};
            overdueReminderTimes.forEach((sentAt, reportId) => {
                stored[reportId] = sentAt;
            });
            localStorage.setItem(
                OVERDUE_REMINDER_STORAGE_KEY,
                JSON.stringify(stored),
            );
        } catch (e) {
            console.warn("Gagal menyimpan waktu pengingat SLA terakhir.", e);
        }
    }

    function getSeenUnhandled24HourAlertIds() {
        try {
            const raw = localStorage.getItem(UNHANDLED_24H_STORAGE_KEY);
            return raw ? new Set(JSON.parse(raw)) : new Set();
        } catch (e) {
            return new Set();
        }
    }

    function markUnhandled24HourAlertAsSeen(id) {
        try {
            const seen = getSeenUnhandled24HourAlertIds();
            seen.add(id);
            localStorage.setItem(
                UNHANDLED_24H_STORAGE_KEY,
                JSON.stringify(Array.from(seen).slice(-200)),
            );
        } catch (e) { }
    }

    const seenAlertIds = getSeenAlertIds();
    const overdueReminderTimes = getOverdueReminderTimes();
    const seenUnhandled24HourAlertIds = getSeenUnhandled24HourAlertIds();
    const pendingUnhandled24HourAlertIds = new Set();
    const unhandledReportsRegistry = new Map();
    const pageStartTime = Date.now();
    // Allow notifications for reports created up to 20 seconds before page load
    const freshThreshold = pageStartTime - 20000;

    window.addEventListener("storage", (event) => {
        if (event.key !== OVERDUE_REMINDER_STORAGE_KEY || !event.newValue) return;

        try {
            const stored = JSON.parse(event.newValue);
            if (!stored || typeof stored !== "object" || Array.isArray(stored)) return;

            overdueReminderTimes.clear();
            Object.entries(stored).forEach(([id, timestamp]) => {
                if (typeof timestamp === "number" && Number.isFinite(timestamp)) {
                    overdueReminderTimes.set(id, timestamp);
                }
            });
        } catch (error) {
            console.warn("Gagal menyinkronkan waktu pengingat SLA antar-tab.", error);
        }
    });

    // Helper: Parse Timestamp
    function parseTimestamp(rawTime, item = {}) {
        if (item.timestamp && typeof item.timestamp === "number" && item.timestamp > 0) {
            return item.timestamp < 10000000000 ? item.timestamp * 1000 : item.timestamp;
        }
        if (item.created_at && typeof item.created_at === "number" && item.created_at > 0) {
            return item.created_at < 10000000000 ? item.created_at * 1000 : item.created_at;
        }
        if (!rawTime || rawTime === "-") return Date.now();
        if (typeof rawTime === "number" && rawTime > 0) {
            return rawTime < 10000000000 ? rawTime * 1000 : rawTime;
        }
        const str = String(rawTime).trim();
        if (/^\d+$/.test(str)) {
            const num = parseInt(str, 10);
            return num < 10000000000 ? num * 1000 : num;
        }
        const matchWaktu = str.match(/^(\d{4}-\d{2}-\d{2})\s+waktu\s+(\d{2}:\d{2}(?::\d{2})?)$/i);
        if (matchWaktu) {
            const d = new Date(`${matchWaktu[1]}T${matchWaktu[2]}`);
            if (!isNaN(d.getTime())) return d.getTime();
        }
        const matchIso = str.match(/^(\d{4}-\d{2}-\d{2})\s+(\d{2}:\d{2}(?::\d{2})?)$/);
        if (matchIso) {
            const d = new Date(`${matchIso[1]}T${matchIso[2]}`);
            if (!isNaN(d.getTime())) return d.getTime();
        }
        const parsed = new Date(str);
        if (!isNaN(parsed.getTime())) return parsed.getTime();
        return Date.now();
    }

    function escapeHtml(str) {
        if (str === null || str === undefined) return "";
        return String(str)
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    // 5. Toast Rendering & Timer (12 Seconds with Pause on Hover)
    function showEmergencyToast(data) {
        const toastId = "toast_" + (data.id || Math.random().toString(36).substring(2, 9));

        // Prevent duplicate DOM cards
        if (document.getElementById(toastId)) return;

        const card = document.createElement("div");
        card.id = toastId;
        card.className = "emergency-toast-card";

        const sourceLabel = data.source === "perumahan" ? "Darurat Perumahan" : "Darurat Publik";
        const sourceBadgeClass = data.source === "perumahan" ? "badge-source-perumahan" : "badge-source-public";
        const typeLabel = data.type || (data.source === "perumahan" ? "Perumahan" : "Publik");

        const targetUrl = data.targetUrl || (role === "petugas" ? (window.appUrls?.petugasDashboard || "/petugas/dashboard") : (window.appUrls?.dashboard || "/dashboard"));

        let timeDisplay = "Baru saja";
        if (data.time) {
            const d = new Date(data.time);
            if (!isNaN(d.getTime())) {
                const hours = String(d.getHours()).padStart(2, "0");
                const minutes = String(d.getMinutes()).padStart(2, "0");
                timeDisplay = `${hours}:${minutes}`;
            }
        }

        let infoItemsHtml = "";
        if (data.phone && data.phone !== "-") {
            infoItemsHtml += `
                <div class="emergency-toast-info-item">
                    <i class="fa-solid fa-phone"></i>
                    <span>${escapeHtml(data.phone)}</span>
                </div>
            `;
        }
        if (data.location && data.location !== "-") {
            infoItemsHtml += `
                <div class="emergency-toast-info-item">
                    <i class="fa-solid fa-location-dot"></i>
                    <span>${escapeHtml(maskLocation(data.location))}</span>
                </div>
            `;
        }
        if (data.note && data.note !== "-") {
            infoItemsHtml += `
                <div class="emergency-toast-info-item item-note">
                    <i class="fa-solid fa-comment-dots"></i>
                    <span>"${escapeHtml(data.note)}"</span>
                </div>
            `;
        }

        card.innerHTML = `
            <div class="emergency-toast-header">
                <div class="emergency-toast-badge-group">
                    <span class="emergency-toast-badge ${sourceBadgeClass}">
                        <span class="emergency-pulse-icon"></span>
                        ${escapeHtml(sourceLabel)}
                    </span>
                    <span class="emergency-toast-badge badge-type">
                        ${escapeHtml(typeLabel)}
                    </span>
                </div>
                <button type="button" class="emergency-toast-close" title="Tutup Notifikasi" aria-label="Tutup">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            <div class="emergency-toast-body">
                <div class="emergency-toast-title-row">
                    <span class="emergency-toast-sender" title="${escapeHtml(data.senderName || 'Warga')}">
                        <i class="fa-solid fa-triangle-exclamation" style="color: #ef4444; font-size: 13px;"></i>
                        ${escapeHtml(data.senderName || 'Warga')}
                    </span>
                    <span class="emergency-toast-time">${escapeHtml(timeDisplay)}</span>
                </div>
                <div class="emergency-toast-info-list">
                    ${infoItemsHtml}
                </div>
                <div class="emergency-toast-actions">
                    <a href="${targetUrl}" class="emergency-toast-btn-view">
                        <i class="fa-solid fa-arrow-up-right-from-square"></i>
                        <span>Lihat Laporan</span>
                    </a>
                </div>
            </div>
            <div class="emergency-toast-progress-wrap">
                <div class="emergency-toast-progress-bar"></div>
            </div>
        `;

        container.prepend(card);
        playEmergencyChime();

        // 12 Seconds Timer with Hover Pause
        const TOTAL_DURATION = 12000;
        let startTime = Date.now();
        let remainingTime = TOTAL_DURATION;
        let timer = null;

        function closeCard() {
            if (timer) clearTimeout(timer);
            card.classList.add("toast-closing");
            setTimeout(() => {
                if (card.parentNode) card.parentNode.removeChild(card);
            }, 320);
        }

        function startTimer() {
            startTime = Date.now();
            timer = setTimeout(closeCard, remainingTime);
        }

        function pauseTimer() {
            clearTimeout(timer);
            remainingTime -= (Date.now() - startTime);
            if (remainingTime < 500) remainingTime = 500;
        }

        startTimer();

        // Hover events
        card.addEventListener("mouseenter", pauseTimer);
        card.addEventListener("mouseleave", startTimer);

        // Close button click
        const btnClose = card.querySelector(".emergency-toast-close");
        if (btnClose) {
            btnClose.addEventListener("click", (e) => {
                e.stopPropagation();
                closeCard();
            });
        }
    }

    // 5b. Overdue Escalation Toast (Peringatan Keterlambatan Respons Petugas)
    function showOverdueEscalationToast(data, slaResult) {
        const toastId = "overdue_toast_" + (data.id || Math.random().toString(36).substring(2, 9));
        if (document.getElementById(toastId)) return;

        const card = document.createElement("div");
        card.id = toastId;
        card.className = "emergency-toast-card toast-overdue";

        const targetUrl = data.targetUrl || (role === "petugas" ? (window.appUrls?.petugasDashboard || "/petugas/dashboard") : (window.appUrls?.dashboard || "/dashboard"));

        card.innerHTML = `
            <div class="emergency-toast-header" style="background: linear-gradient(135deg, rgba(220, 38, 38, 0.22) 0%, rgba(220, 38, 38, 0.05) 100%); border-bottom-color: rgba(220, 38, 38, 0.35);">
                <div class="emergency-toast-badge-group">
                    <span class="emergency-toast-badge toast-badge-overdue">
                        <i class="fa-solid fa-triangle-exclamation"></i>
                        RESPON TERLAMBAT (> ${getSlaThresholdMinutes()}M)
                    </span>
                    <span class="toast-overdue-timer">
                        <i class="fa-regular fa-clock"></i>
                        ${escapeHtml(slaResult.durationText)}
                    </span>
                </div>
                <button type="button" class="emergency-toast-close" title="Tutup Notifikasi" aria-label="Tutup">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            <div class="emergency-toast-body">
                <div class="emergency-toast-title-row">
                    <span class="emergency-toast-sender" style="color: #dc2626; font-weight: 800;" title="${escapeHtml(data.senderName || 'Warga')}">
                        <i class="fa-solid fa-bell-slash" style="color: #dc2626; font-size: 13px;"></i>
                        Peringatan: Belum Ditangani Petugas!
                    </span>
                </div>
                <div class="emergency-toast-info-list">
                    <div class="emergency-toast-info-item">
                        <i class="fa-solid fa-user"></i>
                        <strong>${escapeHtml(data.senderName || 'Warga')}</strong> ${data.phone && data.phone !== '-' ? `(${escapeHtml(data.phone)})` : ''}
                    </div>
                    <div class="emergency-toast-info-item">
                        <i class="fa-solid fa-location-dot"></i>
                        <span>${escapeHtml(maskLocation(data.location || '-'))}</span>
                    </div>
                    ${data.note && data.note !== '-' ? `
                        <div class="emergency-toast-info-item item-note">
                            <i class="fa-solid fa-comment-dots"></i>
                            <span>"${escapeHtml(data.note)}"</span>
                        </div>
                    ` : ''}
                </div>
                <div class="emergency-toast-actions">
                    <a href="${targetUrl}" class="emergency-toast-btn-view" style="background: #dc2626; border-color: #b91c1c; box-shadow: 0 4px 12px rgba(220, 38, 38, 0.4);">
                        <i class="fa-solid fa-person-running"></i>
                        <span>Tangani Laporan Sekarang</span>
                    </a>
                </div>
            </div>
            <div class="emergency-toast-progress-wrap">
                <div class="emergency-toast-progress-bar" style="background: linear-gradient(90deg, #dc2626 0%, #b91c1c 100%);"></div>
            </div>
        `;

        container.prepend(card);
        playOverdueEscalationChime();

        const TOTAL_DURATION = 15000;
        let startTime = Date.now();
        let remainingTime = TOTAL_DURATION;
        let timer = null;

        function closeCard() {
            if (timer) clearTimeout(timer);
            card.classList.add("toast-closing");
            setTimeout(() => {
                if (card.parentNode) card.parentNode.removeChild(card);
            }, 320);
        }

        function startTimer() {
            startTime = Date.now();
            timer = setTimeout(closeCard, remainingTime);
        }

        function pauseTimer() {
            clearTimeout(timer);
            remainingTime -= (Date.now() - startTime);
            if (remainingTime < 500) remainingTime = 500;
        }

        startTimer();
        card.addEventListener("mouseenter", pauseTimer);
        card.addEventListener("mouseleave", startTimer);

        const btnClose = card.querySelector(".emergency-toast-close");
        if (btnClose) {
            btnClose.addEventListener("click", (e) => {
                e.stopPropagation();
                closeCard();
            });
        }
    }

    function showUnhandled24HourToast(data) {
        const toastId = `unhandled_24h_toast_${data.id}`;
        if (document.getElementById(toastId)) return;

        const card = document.createElement("div");
        card.id = toastId;
        card.className = "emergency-toast-card toast-overdue";

        const reportUrl = role === "petugas"
            ? `${window.appUrls?.petugasHistory || "/petugas/riwayat-laporan"}?reportId=${encodeURIComponent(data.reportId)}`
            : (window.appUrls?.recapPublic || "/recap-public");
        const reportTime = new Intl.DateTimeFormat("id-ID", {
            dateStyle: "medium",
            timeStyle: "short",
        }).format(new Date(data.reportCreatedAt));

        card.innerHTML = `
            <div class="emergency-toast-header">
                <div class="emergency-toast-badge-group">
                    <span class="emergency-toast-badge toast-badge-overdue">
                        <i class="fa-solid fa-triangle-exclamation"></i>
                        BELUM DITANGANI 24 JAM
                    </span>
                </div>
                <button type="button" class="emergency-toast-close" title="Tutup Notifikasi" aria-label="Tutup">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            <div class="emergency-toast-body">
                <div class="emergency-toast-title-row">
                    <strong class="emergency-toast-sender">
                        Peringatan: Laporan Panic Button belum ditangani selama 24 jam.
                    </strong>
                </div>
                <div class="emergency-toast-info-list">
                    <div class="emergency-toast-info-item">
                        <i class="fa-solid fa-hashtag"></i>
                        <span>ID Laporan: ${escapeHtml(data.reportId)}</span>
                    </div>
                    <div class="emergency-toast-info-item">
                        <i class="fa-regular fa-clock"></i>
                        <span>Waktu laporan: ${escapeHtml(reportTime)}</span>
                    </div>
                </div>
                <div class="emergency-toast-actions">
                    <a href="${escapeHtml(reportUrl)}" class="emergency-toast-btn-view">
                        <i class="fa-solid fa-arrow-up-right-from-square"></i>
                        <span>Lihat Laporan</span>
                    </a>
                </div>
            </div>
            <div class="emergency-toast-progress-wrap">
                <div class="emergency-toast-progress-bar"></div>
            </div>
        `;

        container.prepend(card);
        playOverdueEscalationChime();

        let remainingTime = 15000;
        let timer = null;
        let startTime = Date.now();

        function closeCard() {
            if (timer) clearTimeout(timer);
            card.classList.add("toast-closing");
            setTimeout(() => {
                if (card.parentNode) card.parentNode.removeChild(card);
            }, 320);
        }

        function startTimer() {
            startTime = Date.now();
            timer = setTimeout(closeCard, remainingTime);
        }

        function pauseTimer() {
            clearTimeout(timer);
            remainingTime = Math.max(500, remainingTime - (Date.now() - startTime));
        }

        startTimer();
        card.addEventListener("mouseenter", pauseTimer);
        card.addEventListener("mouseleave", startTimer);

        card.querySelector(".emergency-toast-close")?.addEventListener("click", (event) => {
            event.stopPropagation();
            closeCard();
        });
    }

    // 6. Realtime Listener: DB1 (Perumahan Monitor)
    const activePerumahanListeners = new Set();
    const daftarRef = ref(db1, "daftar_perumahan");

    onValue(daftarRef, (snapshot) => {
        const daftar = snapshot.val() || {};
        Object.entries(daftar).forEach(([pKey, pName]) => {
            if (activePerumahanListeners.has(pKey)) return;
            activePerumahanListeners.add(pKey);

            const clusterName = typeof pName === "string" ? pName : pKey;
            const monitorQuery = query(ref(db1, `perumahan/${pKey}/monitor`), limitToLast(20));

            onValue(monitorQuery, (mSnap) => {
                const monitorData = mSnap.val() || {};
                Object.entries(monitorData).forEach(([mId, mVal]) => {
                    if (!mVal || typeof mVal !== "object") return;
                    const reportKey = `p_${pKey}_${mId}`;
                    const rawTime = mVal.time || mVal.waktu || mVal.timestamp || mVal.created_at;
                    const ts = parseTimestamp(rawTime, mVal);
                    const status = String(mVal.status || "").toLowerCase().trim();

                    const houseNo = mVal.houseNumber || mVal.no_rumah || mVal.house_number;
                    const location = houseNo ? `Rumah No. ${houseNo} (${clusterName})` : clusterName;
                    const isIoT = mVal.device && !mVal.device.toLowerCase().includes("web");
                    const type = isIoT ? "Tombol IoT Perumahan" : "Aplikasi Web Warga";
                    const targetUrl = role === "petugas" ? (window.appUrls?.petugasDashboard || "/petugas/dashboard") : (window.appUrls?.dashboard || "/dashboard");

                    // Status registry untuk pemantauan keterlambatan
                    const isResolved = status === "selesai" || status === "completed" || status === "done" || status === "tuntas" || status === "diproses" || status === "proses";
                    if (isResolved) {
                        unhandledReportsRegistry.delete(reportKey);
                        seenAlertIds.add(reportKey);
                        markAlertAsSeen(reportKey);
                        return;
                    }

                    // Daftarkan laporan yang masih belum ditangani ke registry
                    unhandledReportsRegistry.set(reportKey, {
                        id: reportKey,
                        source: "perumahan",
                        type: type,
                        senderName: mVal.name || mVal.nama || mVal.username || "Warga Perumahan",
                        phone: mVal.phone || mVal.phoneNumber || mVal.telepon || "-",
                        location: location,
                        note: mVal.message || mVal.pesan || mVal.keterangan || mVal.note || "-",
                        time: ts,
                        targetUrl: targetUrl
                    });

                    // Cek toast laporan baru
                    if (seenAlertIds.has(reportKey)) return;

                    if (ts < freshThreshold) {
                        seenAlertIds.add(reportKey);
                        markAlertAsSeen(reportKey);
                        return;
                    }

                    seenAlertIds.add(reportKey);
                    markAlertAsSeen(reportKey);

                    showEmergencyToast({
                        id: reportKey,
                        source: "perumahan",
                        type: type,
                        senderName: mVal.name || mVal.nama || mVal.username || "Warga Perumahan",
                        phone: mVal.phone || mVal.phoneNumber || mVal.telepon || "-",
                        location: location,
                        note: mVal.message || mVal.pesan || mVal.keterangan || mVal.note || "-",
                        time: ts,
                        targetUrl: targetUrl
                    });
                });
            }, (err) => {
                console.warn(`Perumahan ${pKey} notification monitor error:`, err);
            });
        });
    }, (err) => {
        console.warn("daftar_perumahan notification listener error:", err);
    });

    // 7. Realtime Listener: DB2 (public_panics)
    const publicPanicsQuery = query(ref(db2, "public_panics"), limitToLast(25));
    onValue(publicPanicsQuery, (snapshot) => {
        const panicsData = snapshot.val() || {};
        Object.entries(panicsData).forEach(([pId, pVal]) => {
            if (!pVal || typeof pVal !== "object") return;
            const reportKey = `pub_panic_${pId}`;
            const rawTime = pVal.created_at || pVal.timestamp;
            const ts = parseTimestamp(rawTime, pVal);
            const status = String(pVal.status || "").toLowerCase().trim();

            const isIoT = Boolean(pVal.assigned_device || pVal.assigned_zone);
            const type = isIoT ? `Tombol IoT (${pVal.assigned_device || pVal.assigned_zone || 'Zona'})` : "Aplikasi Web Publik";
            const targetUrl = role === "petugas" ? (window.appUrls?.petugasDashboard || "/petugas/dashboard") : (window.appUrls?.recapPublic || "/recap-public");

            const isResolved = status === "selesai" || status === "completed" || status === "done" || status === "diproses" || status === "proses";
            if (isResolved) {
                unhandledReportsRegistry.delete(reportKey);
                seenAlertIds.add(reportKey);
                markAlertAsSeen(reportKey);
                return;
            }

            // Daftarkan laporan aktif yang belum ditangani
            unhandledReportsRegistry.set(reportKey, {
                id: reportKey,
                source: "public",
                type: type,
                senderName: pVal.senderName || pVal.name || pVal.user_name || "Pengguna Publik",
                phone: pVal.phone || pVal.telepon || "-",
                location: pVal.address || pVal.lokasi || (pVal.latitude ? `${pVal.latitude}, ${pVal.longitude}` : "Area Publik"),
                note: pVal.description || pVal.note || pVal.keterangan || "-",
                time: ts,
                targetUrl: targetUrl
            });

            if (seenAlertIds.has(reportKey)) return;

            if (ts < freshThreshold) {
                seenAlertIds.add(reportKey);
                markAlertAsSeen(reportKey);
                return;
            }

            seenAlertIds.add(reportKey);
            markAlertAsSeen(reportKey);

            showEmergencyToast({
                id: reportKey,
                source: "public",
                type: type,
                senderName: pVal.senderName || pVal.name || pVal.user_name || "Pengguna Publik",
                phone: pVal.phone || pVal.telepon || "-",
                location: pVal.address || pVal.lokasi || (pVal.latitude ? `${pVal.latitude}, ${pVal.longitude}` : "Area Publik"),
                note: pVal.description || pVal.note || pVal.keterangan || "-",
                time: ts,
                targetUrl: targetUrl
            });
        });
    }, (err) => {
        console.warn("public_panics notification listener error:", err);
    });

    // 7b. Realtime Listener: Registered-user panic reports overdue by 24 hours
    const unhandled24HourAlertsRef = ref(db2, "system_settings/unhandled_24h_alerts");
    onValue(unhandled24HourAlertsRef, async (snapshot) => {
        const alerts = snapshot.val() || {};

        for (const [alertKey, alert] of Object.entries(alerts)) {
            if (
                !alert ||
                typeof alert !== "object" ||
                alert.event_type !== "unhandled_24h" ||
                alert.source !== "public_panics" ||
                alert.alert_id !== alertKey ||
                typeof alert.report_id !== "string" ||
                alert.report_id === "" ||
                alert.report_id.includes("/") ||
                typeof alert.user_id !== "string" ||
                alert.user_id.trim() === "" ||
                alert.user_id.trim().toLowerCase() === "guest" ||
                seenUnhandled24HourAlertIds.has(alertKey) ||
                pendingUnhandled24HourAlertIds.has(alertKey)
            ) {
                continue;
            }

            pendingUnhandled24HourAlertIds.add(alertKey);

            try {
                const reportSnapshot = await get(
                    ref(db2, `public_panics/${alert.report_id}`),
                );
                if (!reportSnapshot.exists()) continue;

                const report = reportSnapshot.val();
                if (
                    !report ||
                    report.is_guest !== false ||
                    typeof report.user_id !== "string" ||
                    report.user_id.trim() !== alert.user_id.trim() ||
                    typeof report.status !== "string" ||
                    !["active", "menunggu"].includes(report.status.toLowerCase().trim()) ||
                    typeof report.created_at !== "number" ||
                    !Number.isSafeInteger(report.created_at) ||
                    report.created_at !== alert.report_created_at
                ) {
                    continue;
                }

                seenUnhandled24HourAlertIds.add(alertKey);
                markUnhandled24HourAlertAsSeen(alertKey);
                showUnhandled24HourToast({
                    id: alertKey,
                    reportId: alert.report_id,
                    reportCreatedAt: report.created_at,
                });
            } catch (error) {
                console.error(
                    `Gagal memvalidasi alert 24 jam ${alertKey}. Periksa akses Firebase ke public_panics/${alert.report_id}; aturan Firebase mungkin menolak pembacaan.`,
                    error,
                );
            } finally {
                pendingUnhandled24HourAlertIds.delete(alertKey);
            }
        }
    }, (error) => {
        console.error(
            "Listener alert 24 jam gagal membaca system_settings/unhandled_24h_alerts. Periksa akses Firebase; aturan Firebase mungkin menolak pembacaan.",
            error,
        );
    });

    // 8. Realtime Listener: DB2 (reports)
    const publicReportsQuery = query(ref(db2, "reports"), limitToLast(20));
    onValue(publicReportsQuery, (snapshot) => {
        const reportsData = snapshot.val() || {};
        Object.entries(reportsData).forEach(([rId, rVal]) => {
            if (!rVal || typeof rVal !== "object") return;
            const reportKey = `pub_rep_${rId}`;
            const rawTime = rVal.timestamp || rVal.created_at;
            const ts = parseTimestamp(rawTime, rVal);
            const status = String(rVal.status || "").toLowerCase().trim();
            const targetUrl = role === "petugas" ? (window.appUrls?.petugasDashboard || "/petugas/dashboard") : (window.appUrls?.recapPublic || "/recap-public");

            const isResolved = status === "selesai" || status === "completed" || status === "done" || status === "diproses" || status === "proses";
            if (isResolved) {
                unhandledReportsRegistry.delete(reportKey);
                seenAlertIds.add(reportKey);
                markAlertAsSeen(reportKey);
                return;
            }

            unhandledReportsRegistry.set(reportKey, {
                id: reportKey,
                source: "public",
                type: rVal.device || "Laporan Publik",
                senderName: rVal.user_name || rVal.name || "Pengguna Publik",
                phone: rVal.phone || rVal.telepon || "-",
                location: rVal.location || rVal.address || "Area Publik",
                note: rVal.description || rVal.note || rVal.keterangan || "-",
                time: ts,
                targetUrl: targetUrl
            });

            if (seenAlertIds.has(reportKey)) return;

            if (ts < freshThreshold) {
                seenAlertIds.add(reportKey);
                markAlertAsSeen(reportKey);
                return;
            }

            seenAlertIds.add(reportKey);
            markAlertAsSeen(reportKey);

            showEmergencyToast({
                id: reportKey,
                source: "public",
                type: rVal.device || "Laporan Publik",
                senderName: rVal.user_name || rVal.name || "Pengguna Publik",
                phone: rVal.phone || rVal.telepon || "-",
                location: rVal.location || rVal.address || "Area Publik",
                note: rVal.description || rVal.note || rVal.keterangan || "-",
                time: ts,
                targetUrl: targetUrl
            });
        });
    }, (err) => {
        console.warn("reports notification listener error:", err);
    });

    // 9. Realtime Listener: DB2 (panicChannels IoT hardware direct triggers)
    const channelsRef = ref(db2, "panicChannels");
    onValue(channelsRef, (snapshot) => {
        const channelsData = snapshot.val() || {};
        Object.entries(channelsData).forEach(([zoneName, zoneData]) => {
            if (!zoneData || typeof zoneData !== "object") return;
            Object.entries(zoneData).forEach(([devKey, devVal]) => {
                if (!devVal || typeof devVal !== "object") return;
                if (devVal.active !== true) return;

                const assignedPanicId = devVal.assigned_panic_id || "";
                if (assignedPanicId) return;

                const channelKey = `hw_${zoneName}_${devKey}_${devVal.last_update || "act"}`;
                const ts = devVal.last_update || Date.now();

                if (seenAlertIds.has(channelKey)) return;

                if (ts < freshThreshold) {
                    seenAlertIds.add(channelKey);
                    markAlertAsSeen(channelKey);
                    return;
                }

                seenAlertIds.add(channelKey);
                markAlertAsSeen(channelKey);

                showEmergencyToast({
                    id: channelKey,
                    source: "public",
                    type: `Tombol Fisik IoT (${zoneName})`,
                    senderName: devVal.device || "Tombol Hardware IoT",
                    phone: "-",
                    location: devVal.lokasi || zoneName,
                    note: "Tombol darurat fisik IoT diaktifkan langsung",
                    time: ts,
                    targetUrl: role === "petugas" ? (window.appUrls?.petugasDashboard || "/petugas/dashboard") : (window.appUrls?.dashboard || "/dashboard")
                });
            });
        });
    }, (err) => {
        console.warn("panicChannels notification listener error:", err);
    });

    // 10. Periodic SLA Overdue Escalation Checker (5-minute reminders)
    function checkOverdueReports() {
        const slaMinutes = getSlaThresholdMinutes();
        const now = Date.now();
        unhandledReportsRegistry.forEach((report, key) => {
            const sla = evaluateReportSla(report.time, slaMinutes);
            const lastSentAt = overdueReminderTimes.get(key);
            if (
                sla.isOverdue &&
                (lastSentAt === undefined ||
                    now - lastSentAt >= OVERDUE_REMINDER_INTERVAL_MS)
            ) {
                markOverdueReminderSent(key, now);
                showOverdueEscalationToast(report, sla);
            }
        });
    }

    // Jalankan pemeriksaan keterlambatan setiap 8 detik
    setInterval(checkOverdueReports, 8000);

    // Sinkronkan ulang jika batas SLA diubah oleh admin/petugas
    window.addEventListener("panic-sla-changed", () => {
        checkOverdueReports();
    });

})();
