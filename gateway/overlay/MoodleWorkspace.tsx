'use client'

import { createElement, createContext, useContext, useLayoutEffect, type ReactNode } from 'react'
import { DirectionProvider } from '@radix-ui/react-direction'
import { useQuery } from '@tanstack/react-query'
import { getWorkspaceLanguage } from '@/lib/locales'
import { useTranslation } from '@/lib/hooks/use-translation'
import Script from 'next/script'
import { usePathname } from 'next/navigation'
import { moodleCourseId, moodleCourseUrl, moodlePrefix, isManagementRoute } from '@/lib/moodle'

interface Access {
  canManage: boolean
  canOperate: boolean
}

const backToMoodle = {
  fa: 'بازگشت به مودل',
  'en-US': 'Back to Moodle',
  ar: 'العودة إلى مودل',
}

const initialAccess: Access = { canManage: false, canOperate: false }
const AccessContext = createContext<Access>(initialAccess)

export function useMoodleAccess() {
  return useContext(AccessContext)
}

const guideBase = moodlePrefix.split('/moodle-plus/courses/')[0] + '/local/aiquizgen'

export function WorkspaceGuide({ inline = false }: { inline?: boolean }) {
  const { canManage, canOperate } = useMoodleAccess()
  const { i18n } = useTranslation()
  const lang = getWorkspaceLanguage(i18n.resolvedLanguage)
  const management = isManagementRoute(usePathname())
  if (!canManage && !canOperate) return null
  const mode = canManage && (management || !canOperate) ? 'admin' : 'teacher'
  return createElement('mp-guide', { key: lang + mode, lang, mode, course: moodleCourseId,
    variant: inline ? 'inline' : 'header' })
}

export function MoodleWorkspace({ children }: { children: ReactNode }) {
  const { i18n } = useTranslation()
  const language = getWorkspaceLanguage(i18n.resolvedLanguage)
  const direction = i18n.dir(language)
  useLayoutEffect(() => {
    document.documentElement.lang = language
    document.documentElement.dir = direction
  }, [direction, language])
  const { data: access = initialAccess } = useQuery({
    queryKey: ['moodle-access', moodlePrefix],
    queryFn: async (): Promise<Access> => {
      const response = await fetch(`${moodlePrefix}/config`, { cache: 'no-store' })
      if (!response.ok) return initialAccess
      return response.json()
    },
    retry: false,
  })

  return (
    <DirectionProvider dir={direction}>
      <AccessContext.Provider value={access}>
        <Script type="module" src={guideBase + '/study/guide.js?v=2'} />
        <header className="flex h-10 items-center justify-between bg-primary px-4 text-sm text-primary-foreground">
          <a className="rounded-sm underline underline-offset-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" href={moodleCourseUrl}>
            {backToMoodle[language]}
          </a>
          <WorkspaceGuide />
        </header>
        {children}
      </AccessContext.Provider>
    </DirectionProvider>
  )
}
