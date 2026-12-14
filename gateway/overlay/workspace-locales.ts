import { ar } from './ar'
import { enUS } from './en-US'
import { fa } from './fa'

export const resources = {
  fa: { translation: fa },
  'en-US': { translation: enUS },
  ar: { translation: ar },
} as const

export type TranslationKeys = typeof enUS
export type LanguageCode = keyof typeof resources

export const defaultLanguage = 'fa'

export const languages: { code: LanguageCode; label: string }[] = [
  { code: defaultLanguage, label: 'فارسی' },
  { code: 'en-US', label: 'English' },
  { code: 'ar', label: 'العربية' },
]

export function getWorkspaceLanguage(language?: string): LanguageCode {
  const base = language?.toLowerCase().split(/[-_]/)[0]
  if (base === 'en') return 'en-US'
  if (base === 'ar') return 'ar'
  return defaultLanguage
}
