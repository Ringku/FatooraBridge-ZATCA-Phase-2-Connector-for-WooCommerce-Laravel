import i18n from 'i18next'
import { initReactI18next, useTranslation } from 'react-i18next'
import { setLanguage } from '../lib/api'
import type { Locale } from '../lib/format'
import { storage } from '../lib/storage'
import ar from './ar'
import en from './en'

const STORAGE_KEY = 'fb.locale'

function initialLocale(): Locale {
  const stored = storage.get(STORAGE_KEY)
  return stored === 'en' || stored === 'ar' ? stored : 'ar'
}

function applyDocumentLocale(locale: Locale): void {
  setLanguage(locale)
  document.documentElement.lang = locale
  document.documentElement.dir = locale === 'ar' ? 'rtl' : 'ltr'
}

void i18n.use(initReactI18next).init({
  resources: { ar: { translation: ar }, en: { translation: en } },
  lng: initialLocale(),
  fallbackLng: 'ar',
  interpolation: { escapeValue: false },
  returnNull: false,
})

applyDocumentLocale(i18n.language as Locale)
i18n.on('languageChanged', (lng) => {
  applyDocumentLocale(lng as Locale)
  storage.set(STORAGE_KEY, lng)
})

export function useLocale(): { locale: Locale; dir: 'rtl' | 'ltr'; setLocale: (l: Locale) => void } {
  const { i18n: instance } = useTranslation()
  const locale = (instance.language === 'en' ? 'en' : 'ar') as Locale
  return { locale, dir: locale === 'ar' ? 'rtl' : 'ltr', setLocale: (l) => void instance.changeLanguage(l) }
}

export default i18n
