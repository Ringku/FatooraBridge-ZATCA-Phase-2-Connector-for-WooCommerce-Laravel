// Per-browser preferences only (language, environment, selected organization).
// Storage can be unavailable (private mode, blocked site data), so every access is guarded.
export const storage = {
  get(key: string): string | null {
    try {
      return window.localStorage.getItem(key)
    } catch {
      return null
    }
  },
  set(key: string, value: string | null): void {
    try {
      if (value === null) window.localStorage.removeItem(key)
      else window.localStorage.setItem(key, value)
    } catch {
      // Preference is simply not remembered.
    }
  },
}
