'use client'

import { useTranslation } from '@/lib/hooks/use-translation'

export default function PodcastsPage() {
  const { t } = useTranslation()

  return (
    <div className="container mx-auto max-w-6xl px-4 py-8">
      <h1 className="font-display text-2xl font-bold tracking-tight">
        {t('podcasts.listTitle')}
      </h1>
      <p className="mt-2 text-muted-foreground">{t('podcasts.comingSoon')}</p>
    </div>
  )
}
