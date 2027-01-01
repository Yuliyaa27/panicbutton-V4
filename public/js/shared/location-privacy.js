export function maskLocation(location) {
    const value = String(location || "").trim();
    if (!value || value === "-") return "Area umum";

    if (/^-?\d{1,2}(?:\.\d+)?\s*,\s*-?\d{1,3}(?:\.\d+)?$/.test(value)) {
        return "Area umum";
    }

    const parts = value.split(",").map((part) => part.trim()).filter(Boolean);
    return parts.length > 1 ? parts.slice(1, 4).join(", ") : "Area umum";
}

export function getApproximateCoordinates(latitude, longitude) {
    if (
        latitude === null ||
        latitude === undefined ||
        latitude === "" ||
        longitude === null ||
        longitude === undefined ||
        longitude === ""
    ) {
        return null;
    }

    const lat = Number(latitude);
    const lon = Number(longitude);
    if (
        !Number.isFinite(lat) ||
        !Number.isFinite(lon) ||
        lat < -90 ||
        lat > 90 ||
        lon < -180 ||
        lon > 180 ||
        (lat === 0 && lon === 0)
    ) {
        return null;
    }

    return {
        latitude: Math.round(lat * 100) / 100,
        longitude: Math.round(lon * 100) / 100,
    };
}

export function getApproximateMapUrl(latitude, longitude) {
    const coordinates = getApproximateCoordinates(latitude, longitude);
    if (!coordinates) return null;

    return `https://www.google.com/maps?q=${coordinates.latitude},${coordinates.longitude}`;
}
