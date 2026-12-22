"""Export the pinned Open Notebook source and apply the Moodle Plus overlay."""

import argparse
import json
import subprocess
import tarfile
from pathlib import Path

from educational_prompts import install_prompt_migration

REVISION = "6590c0514ab57cfccad6b3a72ba63d6da474b164"
OVERLAY = Path(__file__).with_name("overlay")


def replace(root: Path, name: str, original: str, updated: str) -> None:
    """Stop when an upstream edit no longer matches the pinned text."""
    path = root / name
    contents = path.read_text(encoding="utf-8")
    if contents.count(original) != 1:
        raise ValueError(f"Expected a single overlay match in {name}: {original!r}")
    path.write_text(contents.replace(original, updated), encoding="utf-8")


def replace_section(root: Path, name: str, start: str, end: str, updated: str) -> None:
    contents = (root / name).read_text(encoding="utf-8")
    first = contents.index(start)
    last = contents.index(end, first)
    replace(root, name, contents[first:last], updated)


def install_overlay(root: Path) -> None:
    for name in ("moodle_pdf_api.py", "moodle_media_api.py", "moodle_assistant_api.py",
                 "moodle_assistant_retrieval.py", "moodle_assistant_outline.py"):
        (root / "api" / name).write_bytes((OVERLAY / name).read_bytes())
    for name in ("moodle_pdf.py", "moodle_pdf_worker.py", "moodle_media_worker.py", "moodle_gemini.py", "moodle_source_media.py"):
        (root / "open_notebook" / "utils" / name).write_bytes((OVERLAY / name).read_bytes())
    repository = "open_notebook/database/repository.py"
    replace(root, repository, "    db = AsyncSurreal(get_database_url())",
            '    query_url = os.environ.get("MOODLE_PLUS_DB_QUERY_URL") or get_database_url()\n'
            '    db = AsyncSurreal(query_url)')
    replace(root, repository, "    finally:\n        await db.close()",
            '    finally:\n'
            '        # The HTTP connector owns a session per request.\n'
            '        if not query_url.startswith(("http://", "https://")):\n'
            '            await db.close()')
    (root / "open_notebook/database/moodle_source_embedding.py").write_bytes(
        (OVERLAY / "moodle_source_embedding.py").read_bytes()
    )
    (root / "moodle_worker.py").write_bytes((OVERLAY / "moodle_worker.py").read_bytes())
    replace(root, "supervisord.conf", "surreal-commands-worker --import-modules commands",
            "python moodle_worker.py --import-modules commands")
    embedding = "commands/embedding_commands.py"
    replace(root, embedding, "from open_notebook.database.repository import ensure_record_id, repo_insert, repo_query",
            "from open_notebook.database.moodle_source_embedding import replace_source_embeddings\n"
            "from open_notebook.database.repository import ensure_record_id, repo_query")
    replace(root, embedding, "    2. DELETE existing source_embedding records for this source\n", "")
    replace(root, embedding, '''    3. Detect content type from file path or content
    4. Chunk text using appropriate splitter
    5. Generate embeddings for all chunks in batches
    6. Bulk INSERT source_embedding records''', '''    2. Detect content type and split the saved text
    3. Generate embeddings for all chunks in batches
    4. Publish the entire set in one database transaction''')
    replace_section(root, embedding, "        # 2. DELETE existing embeddings", "        # 3. Detect content type", "")
    replace(root, embedding, "        embeddings = await generate_embeddings(chunks, command_id=cmd_id)",
            "        started = time.monotonic()\n"
            "        embeddings = await generate_embeddings(chunks, command_id=cmd_id)\n"
            "        provider_seconds = time.monotonic() - started")
    replace_section(root, embedding, '        logger.debug(f"Inserting {len(records)} source_embedding records")',
                    "        return {\"chunks_created\": total_chunks}",
                    '        started = time.monotonic()\n'
                    '        await replace_source_embeddings(input_data.source_id, source.full_text, records)\n'
                    '        logger.info("Source {} embeddings generated in {:.2f}s and published in {:.2f}s",\n'
                    '                    input_data.source_id, provider_seconds, time.monotonic() - started)\n\n')
    graph = "open_notebook/graphs/source.py"
    replace(root, "open_notebook/domain/notebook.py", "class Asset(BaseModel):\n",
            "class Asset(BaseModel):\n    moodle_pdf: Optional[dict] = None\n")
    replace(root, graph, '        url=content_state.get("url"), file_path=content_state.get("file_path")\n',
            '        url=content_state.get("url"), file_path=content_state.get("file_path"),\n'
            '        moodle_pdf=extraction.metadata.get("moodle_pdf"),\n')
    replace(root, graph, "    await source.save()\n\n    # NOTE: Notebook associations",
            "    save_started = monotonic()\n"
            "    await source.save()\n"
            "    if source.asset.moodle_pdf:\n"
            '        logger.info("Saved notebook PDF source {} in {:.3f}s", source.id, monotonic() - save_started)\n\n'
            "    # NOTE: Notebook associations")
    replace(root, graph, "from typing import", "from time import monotonic\nfrom typing import")
    for path in (graph, "open_notebook/graphs/transformation.py"):
        replace(root, path, "content = source.full_text", "content = source_input(source)")
    replace(root, "open_notebook/graphs/transformation.py", "from open_notebook.domain.notebook import Source",
            "from open_notebook.utils.moodle_pdf import source_input\nfrom open_notebook.domain.notebook import Source")
    replace(root, graph, "from open_notebook.utils.runtime_capabilities import engine_runtime_missing",
            "from open_notebook.utils.moodle_pdf import native_pdf_upload, prefer_logical_pdf_text, source_input\n"
            "from open_notebook.utils.moodle_source_media import extract_source_media\n"
            "from open_notebook.utils.runtime_capabilities import engine_runtime_missing")
    replace(root, graph, '''        processed = await extract_content(
            url=content_state.get("url"),
            file_path=content_state.get("file_path"),
            content=content_state.get("content"),
            config=config,
        )''', '''        processed = None
        if not content_state.get("content") and not url and config_kwargs.get("document_engine", "auto") != "docling":
            processed = await native_pdf_upload(content_state.get("file_path"))
        if processed is None and not content_state.get("content") and not (url and _is_youtube_url(url)):
            processed = await extract_source_media(content_state.get("file_path"), url or None)
        if processed is None:
            processed = await extract_content(
                url=content_state.get("url"),
                file_path=content_state.get("file_path"),
                content=content_state.get("content"),
                config=config,
            )''')
    replace(root, graph, "    # Since content-core 2.2, empty content",
            '    if "moodle_pdf" not in processed.metadata:\n'
            '        processed = await prefer_logical_pdf_text(processed, content_state.get("file_path"))\n\n'
            "    # Since content-core 2.2, empty content")
    replace(root, "api/routers/sources.py", "    source_data, upload_file = form_data", """    source_data, upload_file = form_data
    if not source_data.notebooks:
        raise HTTPException(status_code=400, detail="Choose a notebook before uploading a source")
    if source_data.transformations:
        raise HTTPException(status_code=400, detail="Run transformations from the notebook after upload")""")
    replace(root, "api/main.py", "from api.auth import PasswordAuthMiddleware\n", """from api.auth import PasswordAuthMiddleware
from api.moodle_pdf_api import router as moodle_pdf_router
from api.moodle_media_api import router as moodle_media_router
from api.moodle_quiz_api import router as moodle_quiz_router
from api.moodle_assistant_api import router as moodle_assistant_router
""")
    replace(root, "api/main.py", "# Include routers\n", """# Include routers
app.include_router(moodle_pdf_router, prefix="/api")
app.include_router(moodle_media_router, prefix="/api")
app.include_router(moodle_quiz_router, prefix="/api")
app.include_router(moodle_assistant_router, prefix="/api")
""")
    replace(root, "api/models.py", "class SourceResponse(BaseModel):",
            "class SourceResponse(BaseModel):\n    page_lengths: Optional[List[int]] = None")
    replace(root, "api/routers/sources.py", "from api.models import (",
            "from open_notebook.utils.moodle_pdf import page_lengths\nfrom api.models import (")
    replace(root, "api/routers/sources.py", '        "full_text": source.full_text,',
            '        "full_text": source.full_text,\n        "page_lengths": page_lengths(source),')
    replace(root / "frontend", "src/lib/types/api.ts", "export interface SourceDetailResponse extends SourceListResponse {",
            "export interface SourceDetailResponse extends SourceListResponse {\n  page_lengths?: number[] | null")
    install_quiz_backend(root)
    # The pinned command client raises ValueError for a missing record in this course's database.
    service = "api/command_service.py"
    replace(root, service, "from open_notebook.exceptions import InvalidInputError\n",
            "from open_notebook.exceptions import InvalidInputError, NotFoundError\n")
    replace(root, service, '''        except Exception as e:
            logger.error(f"Failed to get command status: {e}")''', '''        except ValueError as error:
            if str(error) == f"Command {job_id} not found":
                raise NotFoundError("Command job not found") from error
            raise
        except Exception as e:
            logger.error(f"Failed to get command status: {e}")''')
    front = root / "frontend"
    install_quiz_frontend(front)
    install_study_outputs(root)
    install_source_picker(front)
    install_workspace_locales(front)
    install_podcast_placeholder(front)
    install_light_theme(front)
    # Apply the compatible DOMPurify security update for Mermaid.
    lockfile = front / "package-lock.json"
    lock = json.loads(lockfile.read_text(encoding="utf-8"))
    packages = lock["packages"]
    if packages["node_modules/dompurify"]["version"] != "3.4.18":
        raise ValueError("Pinned DOMPurify version does not match the overlay")
    packages["node_modules/dompurify"] = json.loads((OVERLAY / "dompurify-lock.json").read_text(encoding="utf-8"))
    lockfile.write_text(json.dumps(lock, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
    replace(front, "next.config.ts", "const nextConfig: NextConfig = {", """const basePath = process.env.MOODLE_PLUS_PREFIX
if (!basePath || !/^\\/(?:[A-Za-z0-9_-]+\\/)*moodle-plus\\/courses\\/[1-9][0-9]*$/.test(basePath)) {
  throw new Error('Set MOODLE_PLUS_PREFIX to the course workspace path before building')
}

const nextConfig: NextConfig = {
  basePath,
  env: { NEXT_PUBLIC_MOODLE_PLUS_PREFIX: basePath },""")
    config = front / "next.config.ts"
    text = config.read_text(encoding="utf-8")
    start = text.index("  // API Rewrites:")
    end = text.index("  // Redirect the legacy credentials", start)
    config.write_text(text[:start] + text[end:], encoding="utf-8")
    replace(root, "Dockerfile", "COPY frontend/ ./\nRUN npm run build",
            "COPY frontend/ ./\nARG MOODLE_PLUS_PREFIX\nARG NEXT_PUBLIC_MOODLE_PLUS_PDF_STREAM=0\nRUN npm run build")
    replace(front, "src/proxy.ts", "    return NextResponse.redirect(new URL('/notebooks', request.url))", """    const destination = request.nextUrl.clone()
    destination.pathname = '/notebooks'
    return NextResponse.redirect(destination)""")
    replace(front, "src/lib/config.ts", "import { AppConfig, BackendConfigResponse }", "import { moodlePrefix } from '@/lib/moodle'\nimport { AppConfig, BackendConfigResponse }")
    replace(front, "src/lib/config.ts", "fetch('/config'", "fetch(`${moodlePrefix}/config`")
    replace(front, "src/lib/config.ts", "const defaultApiUrl = ''", "const defaultApiUrl = moodlePrefix")
    replace(front, "src/lib/api/chat.ts", "fetch('/api/chat/execute/stream'", "fetch(`${moodlePrefix}/api/chat/execute/stream`")
    for name in ("src/lib/api/chat.ts", "src/lib/api/search.ts", "src/lib/api/source-chat.ts"):
        path = front / name
        path.write_text("import { moodlePrefix } from '@/lib/moodle'\n" + path.read_text(encoding="utf-8"), encoding="utf-8")
    replace(front, "src/lib/api/search.ts", "'/api/search/ask'", "`${moodlePrefix}/api/search/ask`")
    replace(front, "src/lib/api/source-chat.ts", "`/api/sources/", "`${moodlePrefix}/api/sources/")
    for name in ("src/lib/api/client.ts", "src/lib/hooks/use-notebook-chat.ts"):
        replace(front, name, "window.location.href = '/login'", "window.location.href = moodleLoginUrl")
        path = front / name
        contents = path.read_text(encoding="utf-8")
        imports = contents.index("import ")
        path.write_text(contents[:imports] + "import { moodleLoginUrl } from '@/lib/moodle'\n" + contents[imports:], encoding="utf-8")

    # The gateway has already authorized every dashboard request with Moodle.
    dashboard = front / "src/app/(dashboard)/layout.tsx"
    contents = dashboard.read_text(encoding="utf-8")
    start = contents.index("  const { isAuthenticated, isLoading } = useAuth()")
    end = contents.index("  return (\n    <ErrorBoundary>", start)
    contents = contents[:start] + "  useVersionCheck()\n\n" + contents[end:]
    for line in (
        "import { useAuth } from '@/lib/hooks/use-auth'\n",
        "import { useRouter } from 'next/navigation'\n",
        "import { useEffect, useState } from 'react'\n",
        "import { LoadingSpinner } from '@/components/common/LoadingSpinner'\n",
    ):
        contents = contents.replace(line, "")
    dashboard.write_text(contents, encoding="utf-8")

    sidebar = "src/components/layout/AppSidebar.tsx"
    replace(front, sidebar, "import { useAuth } from '@/lib/hooks/use-auth'", "import { isManagementRoute } from '@/lib/moodle'\nimport { useMoodleAccess } from '@/components/layout/MoodleWorkspace'")
    replace(front, sidebar, "  const navigation = getNavigation(t)", """  const { canManage, canOperate } = useMoodleAccess()
  const navigation = getNavigation(t).filter(section => section.items.some(item =>
    isManagementRoute(item.href) ? canManage : canOperate
  ))""")
    replace(front, sidebar, "  const { logout } = useAuth()\n", "")
    path = front / sidebar
    contents = path.read_text(encoding="utf-8")
    start = contents.index('\n          {isCollapsed ? (\n            <Tooltip>\n              <TooltipTrigger asChild>\n                <Button\n                  variant="outline"')
    end = contents.index('\n        </div>', start)
    if contents[start:end].count('onClick={logout}') != 2:
        raise ValueError("Pinned sidebar logout control does not match the overlay")
    path.write_text(contents[:start] + contents[end:], encoding="utf-8")
    replace(front, sidebar, "  LogOut,\n", "")
    replace(front, sidebar, "          <div\n            className={cn(\n              'mb-4'", "          {canOperate && <div\n            className={cn(\n              'mb-4'")
    replace(front, sidebar, "          </div>\n\n          {navigation.map", "          </div>}\n\n          {navigation.map")
    replace(front, sidebar, "{t('common.appName')}", "{language === 'en-US' ? 'Moodle Plus' : t('common.appName')}")

    palette = "src/components/common/CommandPalette.tsx"
    replace(front, palette, "import { useNotebooks }", "import { isManagementRoute } from '@/lib/moodle'\nimport { useMoodleAccess } from '@/components/layout/MoodleWorkspace'\nimport { useNotebooks }")
    replace(front, palette, "  const navigationItems = useMemo(() => getNavigationItems(t), [t])\n  const createItems = useMemo(() => getCreateItems(t), [t])", """  const { canManage, canOperate } = useMoodleAccess()
  const navigationItems = useMemo(() => getNavigationItems(t).filter(item =>
    isManagementRoute(item.href) ? canManage : canOperate
  ), [t, canManage, canOperate])
  const createItems = useMemo(() => canOperate ? getCreateItems(t) : [], [t, canOperate])""")
    replace(front, palette, "useNotebooks(false)", "useNotebooks(false, canOperate)")
    replace(front, palette, "const showSearchFirst = query.trim()", "const showSearchFirst = canOperate && query.trim()")
    replace(front, palette, "{query.trim() && hasCommandMatch && (", "{canOperate && query.trim() && hasCommandMatch && (")
    replace(front, "src/lib/hooks/use-notebooks.ts", "useNotebooks(archived?: boolean)", "useNotebooks(archived?: boolean, enabled = true)")
    replace(front, "src/lib/hooks/use-notebooks.ts", "    queryKey: [...QUERY_KEYS.notebooks, { archived }],", "    queryKey: [...QUERY_KEYS.notebooks, { archived }],\n    enabled,")
    shell = "src/components/layout/AppShell.tsx"
    replace(front, shell, "import { SetupBanner }", "import { useMoodleAccess } from './MoodleWorkspace'\nimport { SetupBanner }")
    replace(front, shell, "  return (\n    <div className=\"flex h-screen overflow-hidden\">", "  const { canManage } = useMoodleAccess()\n  return (\n    <div className=\"flex h-[calc(100dvh-2.5rem)] overflow-hidden\">")
    replace(front, shell, "flex-1 flex flex-col min-h-0 overflow-hidden", "flex-1 flex flex-col min-h-0 min-w-0 overflow-hidden")
    replace(front, shell, "        <SetupBanner />", "        {canManage && <SetupBanner />}")
    layout = "src/app/layout.tsx"
    replace(front, layout, '<html lang="en"', '<html lang="fa" dir="rtl"')
    replace(front, layout, "import { I18nProvider }", "import { MoodleWorkspace } from '@/components/layout/MoodleWorkspace';\nimport { I18nProvider }")
    replace(front, layout, 'title: "Open Notebook"', 'title: "Moodle Plus"')
    replace(front, layout, "                <ConnectionGuard>\n                  {children}\n                  <Toaster />\n                </ConnectionGuard>", """                <MoodleWorkspace>
                  <ConnectionGuard>
                    {children}
                    <Toaster />
                  </ConnectionGuard>
                </MoodleWorkspace>""")
    column = "src/app/(dashboard)/notebooks/components/SourcesColumn.tsx"
    replace(front, column, "import { AddSourceDialog }", "import { MoodleFileReferences, MoodleFilesDialog, moodleFileLabels, useMoodleFileReferences } from '@/components/sources/MoodleFiles'\nimport { MoodleTransformations } from '@/components/sources/MoodleTransformations'\nimport { AddSourceDialog }")
    replace(front, column, "import { MoodleTransformations }", "import { MoodleQuizDrafts } from '@/components/sources/MoodleQuizDraft'\nimport { MoodleTransformations }")
    replace(front, column, "  const { t } = useTranslation()", "  const { t, language } = useTranslation()")
    replace(front, column, "  const [dropdownOpen, setDropdownOpen]", """  const [moodleOpen, setMoodleOpen] = useState(false)
  const moodleFiles = useMoodleFileReferences(notebookId)
  const moodleText = moodleFileLabels(language)
  const [dropdownOpen, setDropdownOpen]""")
    replace(front, column, "                    <DropdownMenuItem onClick={() => { setDropdownOpen(false); setAddExistingDialogOpen(true); }}>", """                    <DropdownMenuItem onSelect={() => { setDropdownOpen(false); setMoodleOpen(true) }}>
                      <FileText className="h-4 w-4 mr-2" />
                      {moodleText.add}
                    </DropdownMenuItem>
                    <DropdownMenuItem onClick={() => { setDropdownOpen(false); setAddExistingDialogOpen(true); }}>""")
    replace(front, column, "            {isLoading ? (", """            <MoodleFileReferences result={moodleFiles} language={language} />
            <MoodleTransformations notebook={notebookId} sources={sources} files={moodleFiles.isSuccess ? moodleFiles.data.files : []} language={language} />
            <MoodleQuizDrafts notebook={notebookId} sesskey={moodleFiles.data?.sesskey} language={language} />
            {isLoading ? (""")
    replace(front, column, "            ) : !sources || sources.length === 0 ? (\n              <EmptyState", "            ) : !sources || sources.length === 0 ? (\n              !moodleFiles.data?.files.length && <EmptyState")
    replace(front, column, "      <AddSourceDialog\n", """      <MoodleFilesDialog open={moodleOpen} onOpenChange={setMoodleOpen} notebookId={notebookId} language={language} />
      <AddSourceDialog
""")

    library = "src/app/(dashboard)/sources/page.tsx"
    replace(front, library, "import { AddSourceDialog }", "import { MoodleFileReferences, MoodleFilesDialog, moodleFileLabels, useMoodleFileReferences } from '@/components/sources/MoodleFiles'\nimport { AddSourceDialog }")
    replace(front, library, "  const [sourceDialogOpen, setSourceDialogOpen]", """  const [moodleOpen, setMoodleOpen] = useState(false)
  const moodleFiles = useMoodleFileReferences()
  const moodleText = moodleFileLabels(language)
  const [sourceDialogOpen, setSourceDialogOpen]""")
    replace(front, library, "      if (sources.length === 0) return\n\n      switch", """      const target = e.target as HTMLElement | null
      if (e.defaultPrevented || target?.closest('[role="dialog"], button, input, select, textarea, a') || sources.length === 0) return

      switch""")
    replace(front, library, "    <AppShell>\n      {renderContent()}", """    <AppShell>
      <div className="max-h-56 shrink-0 overflow-y-auto border-b px-4 py-2 sm:px-6">
        <Button size="sm" variant="outline" onClick={() => setMoodleOpen(true)}>{moodleText.add}</Button>
        <div className="mt-2"><MoodleFileReferences result={moodleFiles} language={language} /></div>
      </div>
      <MoodleFilesDialog open={moodleOpen} onOpenChange={setMoodleOpen} language={language} />
      {renderContent()}""")

    for name, destination in (
        ("moodle.ts", "src/lib/moodle.ts"),
        ("MoodleWorkspace.tsx", "src/components/layout/MoodleWorkspace.tsx"),
        ("MoodleFiles.tsx", "src/components/sources/MoodleFiles.tsx"),
        ("MoodleFiles.test.tsx", "src/components/sources/MoodleFiles.test.tsx"),
        ("MoodlePdfPreparation.tsx", "src/components/sources/MoodlePdfPreparation.tsx"),
        ("MoodlePdfPreparation.test.tsx", "src/components/sources/MoodlePdfPreparation.test.tsx"),
        ("MoodleMediaPreparation.tsx", "src/components/sources/MoodleMediaPreparation.tsx"),
        ("MoodleQuizFields.tsx", "src/components/sources/MoodleQuizFields.tsx"),
        ("MoodleQuizDraft.tsx", "src/components/sources/MoodleQuizDraft.tsx"),
        ("MoodleQuiz.test.tsx", "src/components/sources/MoodleQuiz.test.tsx"),
        ("MoodleQuiz.tsx", "src/components/sources/MoodleQuiz.tsx"),
        ("MoodleTransformations.tsx", "src/components/sources/MoodleTransformations.tsx"),
        ("SaveToMoodleDialog.tsx", "src/components/sources/SaveToMoodleDialog.tsx"),
    ):
        (front / destination).write_text((OVERLAY / name).read_text(encoding="utf-8-sig"), encoding="utf-8")


def install_light_theme(front: Path) -> None:
    layout = "src/app/layout.tsx"
    replace(front, layout, 'import { themeScript } from "@/lib/theme-script";\n', "")
    replace(front, layout, '    <html lang="en" suppressHydrationWarning>\n'
            '      <head>\n        <script dangerouslySetInnerHTML={{ __html: themeScript }} />\n      </head>',
            '    <html lang="en" className="light" data-theme="light" suppressHydrationWarning>')

    # Keep shared components on light even when the browser has a saved theme or prefers dark.
    store = "src/lib/stores/theme-store.ts"
    replace(front, store, "const themeStorage = createJSONStorage<Pick<ThemeState, 'theme'>>(() => localStorage)",
            "const lightOnly = Boolean(process.env.NEXT_PUBLIC_MOODLE_PLUS_PREFIX)\n"
            "const themeStorage = lightOnly ? undefined : createJSONStorage<Pick<ThemeState, 'theme'>>(() => localStorage)")
    replace(front, store, "      theme: 'system',", "      theme: lightOnly ? 'light' : 'system',")
    replace(front, store, "      setTheme: (theme: Theme) => {\n", "      setTheme: (theme: Theme) => {\n"
            "        if (lightOnly) return\n")
    replace(front, store, "      getSystemTheme: () => {\n", "      getSystemTheme: () => {\n"
            "        if (lightOnly) return 'light'\n")

    sidebar = "src/components/layout/AppSidebar.tsx"
    replace(front, sidebar, "import { ThemeToggle } from '@/components/common/ThemeToggle'\n", "")
    replace(front, sidebar, """                <Tooltip>
                  <TooltipTrigger asChild>
                    <div>
                      <ThemeToggle iconOnly />
                    </div>
                  </TooltipTrigger>
                  <TooltipContent side="right">{t('common.theme')}</TooltipContent>
                </Tooltip>
""", "")
    replace(front, sidebar, "                <ThemeToggle />\n", "")

    palette = "src/components/common/CommandPalette.tsx"
    replace(front, palette, "import { useTheme } from '@/lib/stores/theme-store'\n", "")
    replace(front, palette, "  Sun,\n  Moon,\n  Monitor,\n", "")
    replace(front, palette, """const getThemeItems = (t: TFunction) => [
  { name: t('common.light'), value: 'light' as const, icon: Sun, keywords: ['bright', 'day'] },
  { name: t('common.dark'), value: 'dark' as const, icon: Moon, keywords: ['night'] },
  { name: t('common.system'), value: 'system' as const, icon: Monitor, keywords: ['auto', 'default'] },
]

""", "")
    replace(front, palette, "  const themeItems = useMemo(() => getThemeItems(t), [t])\n", "")
    replace(front, palette, "  const { setTheme } = useTheme()\n", "")
    replace(front, palette, """  const handleTheme = useCallback((theme: 'light' | 'dark' | 'system') => {
    handleSelect(() => setTheme(theme))
  }, [handleSelect, setTheme])

""", "")
    replace(front, palette, "navigation, create, theme, or notebook", "navigation, create, or notebook")
    replace(front, palette, """      themeItems.some(item =>
        item.name.toLowerCase().includes(queryLower) ||
        item.keywords.some(k => k.includes(queryLower))
      ) ||
""", "")
    replace(front, palette, ", createItems, themeItems])", ", createItems])")
    replace(front, palette, """        {/* Theme */}
        <CommandGroup heading={t('navigation.theme')}>
          {themeItems.map((item) => (
            <CommandItem
              key={item.value}
              value={`theme ${item.name} ${item.keywords.join(' ')}`}
              onSelect={() => handleTheme(item.value)}
            >
              <item.icon className="h-4 w-4" />
              <span>{item.name}</span>
            </CommandItem>
          ))}
        </CommandGroup>

""", "")

    design = "src/app/dev/design/page.tsx"
    replace(front, design, "import { Moon, Plus, Sun,", "import { Plus,")
    replace(front, design, 'import { useTheme } from "@/lib/stores/theme-store"\n\n', "")
    replace(front, design, "  const { isDark, setTheme } = useTheme()\n", "")
    replace(front, design, """        <Button
          variant="outline"
          size="icon"
          aria-label="Toggle theme"
          onClick={() => setTheme(isDark ? "light" : "dark")}
        >
          {isDark ? <Sun /> : <Moon />}
        </Button>
""", "")

    css = "src/app/globals.css"
    replace(front, css, "@variant dark (&:where(.dark, .dark *));",
            "@custom-variant dark (&:where(.dark, .dark *));")
    replace(front, css, "    color-scheme: light;", "    color-scheme: only light;")
    replace(front, css, """  --fern: #2e6b4f;
  --fern-deep: #245740;
  --fern-tint: #dfeae2;

  --sage: #5e7a54;
  --sage-deep: #47603f;
  --sage-tint: #e5ebdc;""", """  /* Moodle Boost blue with a separate web-source accent. */
  --fern: #0f6cbf;
  --fern-deep: #0c5699;
  --fern-tint: #e7f0f9;

  --sage: #42638f;
  --sage-deep: #324d70;
  --sage-tint: #e8eff7;""")
    replace(front, css, """  --teal: #0e7268;
  --teal-deep: #095a51;
  --teal-tint: #ddece8;""", """  --teal: #275b89;
  --teal-deep: #1d476d;
  --teal-tint: #e4eff8;""")
    replace(front, css, """  --primary: #2e6b4f;
  --primary-hover: #245740;
  --on-primary: #f1f8f3;""", """  --primary: var(--fern);
  --primary-hover: var(--fern-deep);
  --on-primary: #ffffff;""")
    replace(front, css, """  /* teal evidence washes — the one sanctioned tinted text bg */
  --excerpt-wash: #ecf3f0;
  --best-match: rgba(14, 114, 104, 0.16);
  --best-match-ring: rgba(14, 114, 104, 0.16);""", """  /* Evidence highlights. */
  --excerpt-wash: #edf4fa;
  --best-match: rgba(39, 91, 137, 0.16);
  --best-match-ring: var(--best-match);""")


def install_podcast_placeholder(front: Path) -> None:
    page = front / "src/app/(dashboard)/podcasts/page.tsx"
    page.write_bytes((OVERLAY / "MoodlePodcastsPage.tsx").read_bytes())

    sidebar = "src/components/layout/AppSidebar.tsx"
    palette = "src/components/common/CommandPalette.tsx"
    for path in (sidebar, palette):
        replace(front, path, "openSourceDialog, openNotebookDialog, openPodcastDialog }", "openSourceDialog, openNotebookDialog }")
    replace(front, sidebar, "type CreateTarget = 'source' | 'notebook' | 'podcast'", "type CreateTarget = 'source' | 'notebook'")
    replace(front, sidebar, "    } else if (target === 'podcast') {\n      openPodcastDialog()\n", "")
    replace(front, sidebar, """                <DropdownMenuItem
                  onSelect={(event) => {
                    event.preventDefault()
                    handleCreateSelection('podcast')
                  }}
                  className="gap-2"
                >
                   <Mic className="h-4 w-4" />
                  {t('common.podcast')}
                </DropdownMenuItem>
""", "")
    replace(front, palette, "  { name: t('common.newPodcast'), action: 'podcast', icon: Mic },\n", "")
    replace(front, palette, "      else if (action === 'podcast') openPodcastDialog()\n", "")
    replace(front, palette, "openSourceDialog, openNotebookDialog, openPodcastDialog])", "openSourceDialog, openNotebookDialog])")
    replace(front, palette, "['audio', 'episodes', 'generate']", "['audio', 'episodes']")

    english = "src/lib/locales/en-US/index.ts"
    replace(front, english, "  podcasts: {\n", '  podcasts: {\n    comingSoon: "Coming Soon",\n')
    keys = ("newPodcast", "podcast", "podcastViews", "listDesc", "chooseAView",
            "episodesTab", "templatesTab", "setupRequiredDesc")
    for language in ("en-US", "fa", "ar"):
        catalog = f"src/lib/locales/{language}/index.ts"
        lines = (front / catalog).read_text(encoding="utf-8").splitlines(keepends=True)
        for key in keys:
            index = next(i for i, line in enumerate(lines) if line.lstrip().startswith(f"{key}:"))
            entry = lines[index]
            if entry.rstrip().endswith(":"):
                entry += lines[index + 1]
            replace(front, catalog, entry, "")


def install_workspace_locales(front: Path) -> None:
    locales = front / "src/lib/locales"
    for catalog in locales.glob("*/index.ts"):
        if catalog.parent.name != "en-US":
            catalog.unlink()
    for language in ("fa", "ar"):
        (locales / language).mkdir()
        (locales / language / "index.ts").write_bytes((OVERLAY / f"{language}.ts").read_bytes())
    (locales / "index.ts").write_bytes((OVERLAY / "workspace-locales.ts").read_bytes())

    i18n = "src/lib/i18n.ts"
    replace(front, i18n, "import { resources } from './locales'",
            "import { defaultLanguage, getWorkspaceLanguage, resources } from './locales'")
    replace(front, i18n, "    fallbackLng: 'en-US',",
            "    supportedLngs: Object.keys(resources),\n    fallbackLng: defaultLanguage,")
    replace(front, i18n, "      order: ['localStorage', 'navigator'],",
            "      order: ['localStorage'],\n      convertDetectedLanguage: getWorkspaceLanguage,")

    # Radix already installs this version. Depend on it directly for the direction context.
    for name in ("package.json", "package-lock.json"):
        path = front / name
        contents = path.read_text(encoding="utf-8")
        dependency = '"@radix-ui/react-dropdown-menu": "^2.2.1",'
        line = next(line for line in contents.splitlines() if dependency in line)
        replace(front, name, line, line.replace(dependency, '"@radix-ui/react-direction": "1.2.0",') + "\n" + line)

    english = "src/lib/locales/en-US/index.ts"
    replace(front, english, "    // Keep the same plural keys in every locale, including Russian and Polish forms.",
            '    resultsFound_zero: "{{count}} results found",\n    resultsFound_two: "{{count}} results found",')

    dates = "src/lib/utils/date-locale.ts"
    replace(front, dates,
            "import { zhCN, enUS, zhTW, ptBR, ja, it, fr, ru, bn, ca, es, de, pl, tr, Locale } from 'date-fns/locale'",
            "import { ar, enUS, faIR } from 'date-fns/locale'\nimport { getWorkspaceLanguage } from '@/lib/locales'")
    date_path = front / dates
    contents = date_path.read_text(encoding="utf-8")
    start = contents.index("const LOCALE_MAP:")
    end = contents.index("\n}", start) + len("\n}")
    date_path.write_text(contents[:start] + "const LOCALE_MAP = { fa: faIR, 'en-US': enUS, ar }" + contents[end:],
                         encoding="utf-8")
    replace(front, dates, "Falls back to English (en-US) if the language is not found.", "Falls back to Persian for an unsupported language.")
    replace(front, dates, "(e.g., 'zh-CN', 'en-US')", "(e.g., 'fa', 'en-US', 'ar')")
    replace(front, dates, "export function getDateLocale(language: string): Locale {\n  return LOCALE_MAP[language] || enUS",
            "export function getDateLocale(language: string) {\n  return LOCALE_MAP[getWorkspaceLanguage(language)]")
    replace(front, dates, "  return format(date, pattern, { locale: getDateLocale(language) })", """  const locale = getDateLocale(language)
  if (locale === faIR || locale === ar) {
    return new Intl.DateTimeFormat(locale === faIR ? 'fa-IR' : 'ar-u-ca-gregory', {
      dateStyle: 'medium',
      ...(pattern === 'PPp' && { timeStyle: 'short' }),
    }).format(date)
  }
  return format(date, pattern, { locale })""")

    localize_upstream_tests(front)

    toggle = "src/components/common/LanguageToggle.tsx"
    replace(front, toggle, "languages, type LanguageCode", "getWorkspaceLanguage, languages")
    replace(front, toggle, """// Every language registered in lib/locales is listed, so a new locale can't be
// left out of the menu. Browser-detected codes ("pt", "zh-Hant") match by prefix.
function isActive(code: LanguageCode, current: string): boolean {
  if (code === 'zh-CN') return current === 'zh-CN' || current === 'zh' || current.startsWith('zh-Hans')
  if (code === 'zh-TW') return current === 'zh-TW' || current.startsWith('zh-Hant')
  return current === code || current.startsWith(code.split('-')[0])
}

""", "")
    replace(front, toggle, """  // Keep the actual language code for proper comparison
  const currentLang = language || 'en-US'""", "  const currentLang = getWorkspaceLanguage(language)")
    replace(front, toggle, "isActive(code, currentLang)", "code === currentLang")
    replace(front, toggle, "            onClick={() => setLanguage(code)}", """            onSelect={() => setLanguage(code)}
            aria-current={code === currentLang || undefined}""")
    replace(front, toggle, "<span>{label}</span>", '<span lang={code} dir="auto">{label}</span>')

    sidebar = "src/components/layout/AppSidebar.tsx"
    replace(front, sidebar, "import { useTranslation }", "import { useDirection } from '@radix-ui/react-direction'\nimport { useTranslation }")
    replace(front, sidebar, "  const { t } = useTranslation()", "  const { t, language } = useTranslation()\n  const overlaySide = useDirection() === 'rtl' ? 'left' : 'right'")
    replace(front, sidebar, "side=\"right\">{t('common.create')}", "side={overlaySide}>{t('common.create')}")
    replace(front, sidebar, 'side="right">{item.name}', 'side={overlaySide}>{item.name}')
    replace(front, sidebar, "side={isCollapsed ? 'right' : 'bottom'}", "side={isCollapsed ? overlaySide : 'bottom'}")
    replace(front, sidebar, '<ChevronLeft className="h-4 w-4" />', '<ChevronLeft className="h-4 w-4 rtl:rotate-180" />')

    logical_classes = {
        sidebar: {"border-r": "border-e", "before:-left-1.5": "before:-start-1.5", "mr-2": "me-2"},
        "src/components/ui/dialog.tsx": {"right-4": "end-4", "sm:text-left": "sm:text-start"},
        "src/components/ui/dropdown-menu.tsx": {
            "pl-8": "ps-8", "pr-2": "pe-2", "left-2": "start-2", "ml-auto size-4": "ms-auto size-4 rtl:rotate-180",
            "ml-auto": "ms-auto",
        },
        "src/components/ui/select.tsx": {"pr-8": "pe-8", "pl-2": "ps-2", "right-2": "end-2"},
        "src/app/(dashboard)/sources/page.tsx": {"text-left": "text-start"},
        "src/app/(dashboard)/notebooks/[id]/page.tsx": {
            "h-4 w-4 mr-2": "h-4 w-4 me-2 rtl:rotate-180", "lg:pr-6": "lg:pe-6", "lg:-mr-6": "lg:-me-6",
        },
        "src/app/(dashboard)/notebooks/components/NotebookHeader.tsx": {"text-left": "text-start", "mr-2": "me-2"},
        "src/app/(dashboard)/notebooks/components/SourcesColumn.tsx": {"mr-2": "me-2", "ml-1": "ms-1", "ml-2": "ms-2"},
    }
    for name, changes in logical_classes.items():
        path = front / name
        contents = path.read_text(encoding="utf-8")
        for original, updated in changes.items():
            if original not in contents:
                raise ValueError(f"Expected a direction class in {name}: {original!r}")
            contents = contents.replace(original, updated)
        path.write_text(contents, encoding="utf-8")

    replace(front.parent, "CHANGELOG.md", "## [Unreleased]\n",
            "## [Unreleased]\n\n### Added\n\n- Moodle Plus defaults to Persian and offers English and Arabic, with right-to-left navigation for Persian and Arabic.\n")


def localize_upstream_tests(front: Path) -> None:
    interpolation = "src/lib/locales/interpolation.test.ts"
    path = front / interpolation
    contents = path.read_text(encoding="utf-8")
    start = contents.index("      ['de-DE', 1")
    end = contents.index("    ])('%s with count", start)
    cases = """      ['fa', 0, '0 نتیجه پیدا شد'],
      ['fa', 1, '1 نتیجه پیدا شد'],
      ['fa', 2, '2 نتیجه پیدا شد'],
      ['ar', 0, 'عدد النتائج: 0'],
      ['ar', 1, 'عدد النتائج: 1'],
      ['ar', 2, 'عدد النتائج: 2'],
      ['ar', 5, 'عدد النتائج: 5'],
      ['ar', 12, 'عدد النتائج: 12'],
      ['ar', 100, 'عدد النتائج: 100'],
"""
    path.write_text(contents[:start] + cases + contents[end:], encoding="utf-8")
    replace(front, interpolation, "lng: 'pt-BR'", "lng: 'ar'")
    replace(front, interpolation, "      'podcasts.itemsSelected',", "      'podcasts.itemsSelected',\n      'searchPage.resultsFound',")
    replace(front, "src/app/(dashboard)/notebooks/components/NotebookCard.test.tsx",
            "    ['zh-CN', '操作'],", "    ['fa', 'اقدام‌ها'],\n    ['ar', 'الإجراءات'],")
    replace(front, "src/components/podcasts/ProfileMenus.test.tsx", "['en-US', 'zh-CN']", "['en-US', 'fa', 'ar']")

    dates = "src/lib/utils/date-locale.test.ts"
    replace(front, dates, "enUS, it as itLocale", "ar, enUS, faIR")
    replace(front, dates, """  it('formats Italian dates in Italian', () => {
    expect(getDateLocale('it-IT')).toBe(itLocale)
  })""", """  it('formats Arabic and Persian language variants', () => {
    expect(getDateLocale('ar-SA')).toBe(ar)
    expect(getDateLocale('fa-IR')).toBe(faIR)
  })""")
    replace(front, dates, """  it('falls back to English for unknown codes', () => {
    expect(getDateLocale('xx-XX')).toBe(enUS)
  })""", """  it('falls back to Persian for unsupported codes', () => {
    expect(getDateLocale('it-IT')).toBe(faIR)
  })""")
    replace(front, dates, "    expect(formatDate(date, 'pt-BR')).toBe('14 nov 2026')",
            "    expect(formatDate(date, 'fa')).toBe(new Intl.DateTimeFormat('fa-IR', { dateStyle: 'medium' }).format(date))")
    replace(front, dates, "    expect(formatDateTime(date, 'de-DE')).toContain('15:04')",
            "    expect(formatDateTime(date, 'ar')).toBe(new Intl.DateTimeFormat('ar-u-ca-gregory', { dateStyle: 'medium', timeStyle: 'short' }).format(date))")


def install_source_picker(front: Path) -> None:
    dialog = "src/components/sources/AddSourceDialog.tsx"
    replace(front, dialog, "import { DuplicateSourceDialog }", "import { MoodleFilesDialog } from './MoodleFiles'\nimport { DuplicateSourceDialog }")
    replace(front, dialog, "  const { t } = useTranslation()", "  const { t, language } = useTranslation()\n  const [moodleOpen, setMoodleOpen] = useState(false)")
    replace(front, dialog, "  const currentStepValid = isStepValid(currentStep)", """  if (moodleOpen && open) {
    return <MoodleFilesDialog open onOpenChange={setMoodleOpen} onAttached={handleClose} notebookId={defaultNotebookId} language={language} />
  }

  const currentStepValid = isStepValid(currentStep)""")
    replace(front, dialog, "                onClearUrlErrors={handleClearUrlErrors}",
            "                onClearUrlErrors={handleClearUrlErrors}\n                onChooseMoodle={() => setMoodleOpen(true)}")
    step = "src/components/sources/steps/SourceTypeStep.tsx"
    replace(front, step, 'import { FileIcon, LinkIcon, FileTextIcon }', 'import { moodleFileLabels } from "../MoodleFiles"\nimport { FileIcon, LinkIcon, FileTextIcon, FolderOpen }')
    replace(front, step, "  onClearUrlErrors?: () => void", "  onClearUrlErrors?: () => void\n  onChooseMoodle?: () => void")
    replace(front, step, "urlValidationErrors, onClearUrlErrors }: SourceTypeStepProps) {\n  const { t } = useTranslation()",
            "urlValidationErrors, onClearUrlErrors, onChooseMoodle }: SourceTypeStepProps) {\n  const { t, language } = useTranslation()")
    replace(front, step, "              onValueChange={(value) => field.onChange(value as 'link' | 'upload' | 'text')}",
            """              activationMode={onChooseMoodle ? "manual" : "automatic"}
              onValueChange={(value) => {
                if (value === 'moodle') onChooseMoodle?.()
                else field.onChange(value as 'link' | 'upload' | 'text')
              }}""")
    replace(front, step, '<TabsList className="grid w-full grid-cols-3">', '<TabsList className={onChooseMoodle ? "grid h-auto w-full grid-cols-2 sm:grid-cols-4" : "grid w-full grid-cols-3"}>')
    replace(front, step, "              </TabsList>", """                {onChooseMoodle && (
                  <TabsTrigger value="moodle" className="gap-2">
                    <FolderOpen aria-hidden className="h-4 w-4" />
                    {moodleFileLabels(language).add}
                  </TabsTrigger>
                )}
              </TabsList>""")


def install_quiz_frontend(front: Path) -> None:
    types = "src/lib/types/transformations.ts"
    replace(front, types, "export interface Transformation {", "import type { QuizProfile } from '@/components/sources/MoodleQuizFields'\n\nexport interface Transformation {\n  quiz_profile?: QuizProfile | null")
    for model in ("CreateTransformationRequest", "UpdateTransformationRequest"):
        opening = f"export interface {model} {{\n"
        replace(front, types, opening, opening + "  quiz_profile?: QuizProfile | null\n")
    editor = "src/app/(dashboard)/transformations/components/TransformationEditorDialog.tsx"
    replace(front, editor, "import { useTranslation }", "import { QuizProfileFields, type QuizProfile } from '@/components/sources/MoodleQuizFields'\nimport { useTranslation }")
    replace(front, editor, "const transformationSchema = z.object({", "const transformationSchema = z.object({\n  quiz_profile: z.custom<QuizProfile>().nullable().optional(),")
    replace(front, editor, "  const { t } = useTranslation()", "  const { t, language } = useTranslation()")
    replace(front, editor, "    handleSubmit,\n    formState", "    handleSubmit,\n    watch,\n    formState")
    replace(front, editor, "      model_id: source?.model_id ?? null,", "      model_id: source?.model_id ?? null,\n      quiz_profile: source?.quiz_profile ?? null,")
    replace(front, editor, "          model_id: data.model_id || null,", "          model_id: data.model_id || null,\n          quiz_profile: data.quiz_profile ?? null,")
    replace(front, editor, "        model_id: data.model_id || null,\n      })", "        model_id: data.model_id || null,\n        quiz_profile: data.quiz_profile ?? null,\n      })")
    replace(front, editor, '              <div className="flex-1 overflow-y-auto px-6 py-4">', """              <div className="flex-1 overflow-y-auto px-6 py-4 space-y-4">
                <Controller control={control} name="quiz_profile" render={({ field }) =>
                  <QuizProfileFields value={field.value} onChange={field.onChange} language={language} />} />""")
    replace(front, editor, '''                <div className="flex items-center gap-2">
                  <Controller
                    control={control}
                    name="apply_default"''', '''                {!watch('quiz_profile') && <div className="flex items-center gap-2">
                  <Controller
                    control={control}
                    name="apply_default"''')
    replace(front, editor, """                     {t('transformations.suggestDefault')}
                   </Label>
                </div>""", """                     {t('transformations.suggestDefault')}
                   </Label>
                </div>}""")
    step = "src/components/sources/steps/ProcessingStep.tsx"
    replace(front, step, 'import { CheckboxList } from "@/components/ui/checkbox-list"',
            'import { MoodleToolPicker } from "../MoodleToolPicker"')
    replace(front, step, "onToggleTransformation: (transformationId: string)", "onChangeSelection: (ids: string[])")
    replace(front, step, "  onToggleTransformation,", "  onChangeSelection,")
    replace_section(front, step, "  const { t } = useTranslation()", "  return (",
                    "  const { t, language } = useTranslation()\n\n")
    replace_section(front, step, "        <CheckboxList", "      </FormSection>", """        {loading ? <p role="status">{t('common.loading')}</p> :
          <MoodleToolPicker profiles={transformations} language={language} multiple
            selected={selectedTransformations} onChange={onChangeSelection} label={t('sources.selectTransformation')} />}
""")
    dialog = "src/components/sources/AddSourceDialog.tsx"
    replace(front, dialog, "import { useTransformations }", "import { importDefaults } from './MoodleToolPicker'\nimport { useTransformations }")
    replace_section(front, dialog, "  const handleTransformationToggle =", "  // Single source submission", "")
    replace(front, dialog, "onToggleTransformation={handleTransformationToggle}", "onChangeSelection={setSelectedTransformations}")
    for setter in ("\n\n      setSelectedTransformations", "\n      setSelectedTransformations"):
        replace(front, dialog, """      const defaultTransformations = transformations
        .filter(t => t.apply_default)
        .map(t => t.id)""" + setter, "      const defaultTransformations = importDefaults(transformations)" + setter)
    source = "src/components/sources/SourceDetailContent.tsx"
    replace(front, source, "import { MarkdownRenderer } from '@/components/ui/markdown-renderer'",
            "import { MoodleSourceReader } from './MoodleSourceOutline'")
    replace(front, source, """              <MarkdownRenderer>
                {source.full_text || t('sources.noContent')}
              </MarkdownRenderer>""", """              <MoodleSourceReader language={language} lengths={source.page_lengths}
                content={source.full_text || t('sources.noContent')} />""")
    replace(front, source, "import { NotebookAssociations }", "import { MoodleQuiz, quizTransformation } from '@/components/sources/MoodleQuiz'\nimport { moodleQuizLabels } from '@/components/sources/MoodleQuizFields'\nimport { NotebookAssociations }")
    replace(front, source, "  const [selectedTransformation, setSelectedTransformation] = useState<string>('')", """  const [selectedTransformation, setSelectedTransformation] = useState<string>('')
  const quizSelected = selectedTransformation === quizTransformation""")
    replace_section(front, source, "import {\n  Select,", "import {\n  Link as LinkIcon,",
                    "import { MoodleToolPicker } from './MoodleToolPicker'\n")
    replace(front, source, "import { Label } from '@/components/ui/label'\n", "")
    replace(front, source, "  Sparkles,\n", "")
    replace_section(front, source, "                <Label\n                  htmlFor=\"transformation-select\"",
                    "                    size=\"sm\"\n                    onClick={createInsight}", """                <MoodleToolPicker profiles={transformations} language={language}
                  selected={[selectedTransformation]} onChange={ids => setSelectedTransformation(ids[0])}
                  disabled={creatingInsight} label={t('sources.generateNewInsight')}
                  quiz={{ id: quizTransformation, title: moodleQuizLabels(language).generator }} />
                <div className="mt-3 flex justify-end">
                  {!quizSelected && <Button
""")
    replace(front, source, "                  </Button>\n                </div>\n              </div>\n\n              {/* Insights List */}", """                  </Button>}
                </div>
                {quizSelected && <div className="mt-3">
                  <MoodleQuiz key={source.id} associated={source.notebooks ?? []}
                    sourceReadyForQuiz={!!source.full_text?.trim() && !['new', 'queued', 'running', 'failed'].includes(source.status ?? '')}
                    sourceId={source.id} sourceTitle={source.title ?? undefined} language={language} />
                </div>}
              </div>

              {/* Insights List */}""")
    page = "src/app/(dashboard)/sources/[id]/page.tsx"
    replace(front, page, 'className="flex flex-col h-screen"', 'className="moodle-source-page flex flex-col h-screen"')
    replace(front, page, 'className="flex-1 grid gap-6', 'className="moodle-source-grid flex-1 grid gap-6')
    replace(front, page, '        {/* Right column - Chat */}\n        <div className="overflow-y-auto px-4 pb-6">',
            '        {/* Right column - Chat */}\n        <div className="moodle-source-chat overflow-y-auto px-4 pb-6">')
    with (front / "src/app/globals.css").open("a", encoding="utf-8") as output:
        output.write("""
.moodle-source-page:has([data-moodle-quiz]) { height: calc(100dvh - 2.5rem); }
@media (max-width: 1023px) {
  .moodle-source-page:has([data-moodle-quiz]) .moodle-source-grid { grid-template-rows: minmax(0, 1fr); padding-inline: .5rem; }
  .moodle-source-page:has([data-moodle-quiz]) .moodle-source-chat { display: none; }
}
""")


def install_quiz_backend(root: Path) -> None:
    for source, target in (
        ("moodle_quiz_api.py", "api/moodle_quiz_api.py"),
        ("moodle_quiz_profile.py", "open_notebook/domain/moodle_quiz_profile.py"),
    ):
        (root / target).write_bytes((OVERLAY / source).read_bytes())
    migrations = root / "open_notebook/database/migrations"
    (migrations / "30.surrealql").write_text(
        "DEFINE FIELD IF NOT EXISTS quiz_profile ON TABLE transformation FLEXIBLE TYPE option<object>;\n", encoding="utf-8"
    )
    (migrations / "30_down.surrealql").write_text("REMOVE FIELD IF EXISTS quiz_profile ON TABLE transformation;\n", encoding="utf-8")
    migration_manager = "open_notebook/database/async_migrate.py"
    up = '            AsyncMigration.from_file("open_notebook/database/migrations/29.surrealql"),'
    down = '            AsyncMigration.from_file(\n                "open_notebook/database/migrations/29_down.surrealql"\n            ),'
    install_prompt_migration(migrations)
    for entry in (up, down):
        entries = [entry.replace("29", str(version)) for version in range(29, 35)]
        replace(root, migration_manager, entry, "\n".join(entries))
    domain = "open_notebook/domain/transformation.py"
    replace(root, domain, "from open_notebook.domain.base import ObjectModel, RecordModel\n", """from open_notebook.domain.base import ObjectModel, RecordModel
from open_notebook.domain.moodle_quiz_profile import QuizProfile
""")
    replace(root, domain, 'nullable_fields: ClassVar[set[str]] = {"model_id"}', 'nullable_fields: ClassVar[set[str]] = {"model_id", "quiz_profile"}')
    replace(root, domain, "    model_id: Optional[str] = None\n", "    model_id: Optional[str] = None\n    quiz_profile: Optional[QuizProfile] = None\n")
    api_models = "api/models.py"
    replace(root, api_models, "from pydantic import BaseModel, ConfigDict, Field, field_validator, model_validator\n", """from pydantic import BaseModel, ConfigDict, Field, field_validator, model_validator

from open_notebook.domain.moodle_quiz_profile import QuizProfile
""")
    for model in ("TransformationCreate", "TransformationUpdate", "TransformationResponse"):
        line = f"class {model}(BaseModel):\n"
        replace(root, api_models, line, line + "    quiz_profile: Optional[QuizProfile] = None\n")
    transforms = "api/routers/transformations.py"
    replace(root, transforms, "        prompt=transformation.prompt,", "        prompt=transformation.prompt,\n        quiz_profile=transformation.quiz_profile,")
    replace(root, transforms, "            apply_default=transformation_data.apply_default,", """            apply_default=transformation_data.apply_default and transformation_data.quiz_profile is None,
            quiz_profile=transformation_data.quiz_profile,""")
    replace(root, transforms, "        if \"model_id\" in transformation_update.model_fields_set:", """        if "quiz_profile" in transformation_update.model_fields_set:
            transformation.quiz_profile = transformation_update.quiz_profile
        if transformation.quiz_profile is not None:
            transformation.apply_default = False
        if "model_id" in transformation_update.model_fields_set:""")
    graph = "open_notebook/graphs/transformation.py"
    replace(root, graph, "    output: str\n", "    output: str\n    default_instructions: str\n")
    replace(root, graph, """        default_prompts: DefaultPrompts = await DefaultPrompts.get_instance(
            force_reload=True
        )  # type: ignore[assignment]
        if default_prompts.transformation_instructions:
            instructions = (
                f"{default_prompts.transformation_instructions}\\n\\n{instructions}"
            )""", """        shared_instructions = state.get("default_instructions")
        if shared_instructions is None:
            default_prompts: DefaultPrompts = await DefaultPrompts.get_instance(force_reload=True)  # type: ignore[assignment]
            shared_instructions = default_prompts.transformation_instructions
        if shared_instructions:
            instructions = f"{shared_instructions}\\n\\n{instructions}"
""".rstrip())


def install_study_outputs(root: Path) -> None:
    migrations = root / "open_notebook/database/migrations"
    for name in ("32.surrealql", "32_down.surrealql", "33.surrealql", "33_down.surrealql",
                 "34.surrealql", "34_down.surrealql"):
        (migrations / name).write_bytes((OVERLAY / name).read_bytes())
    for module in ("moodle_catalog.py", "moodle_mind_map.py", "moodle_evidence.py", "moodle_study_prompts.py", "moodle_study.py"):
        (root / "open_notebook/graphs" / module).write_bytes((OVERLAY / module).read_bytes())
    # Retain saved Study Guide outputs and the profile settings for a future re-enable.
    domain = "open_notebook/domain/transformation.py"
    replace(root, domain, "from open_notebook.database.repository import ensure_record_id",
            "from open_notebook.database.repository import ensure_record_id\nfrom open_notebook.exceptions import NotFoundError")
    replace(root, domain, "class Transformation(ObjectModel):", """RETIRED_STUDY_GUIDE = "transformation:moodle_study_guide"


class Transformation(ObjectModel):
    @classmethod
    async def get(cls, id: str):
        transformation = await super().get(id)
        if transformation.id == RETIRED_STUDY_GUIDE:
            raise NotFoundError(f"Transformation with id {id} not found")
        return transformation
""")
    transforms = "api/routers/transformations.py"
    replace(root, transforms, "from open_notebook.domain.transformation import DefaultPrompts, Transformation",
            """from open_notebook.graphs.moodle_catalog import builtin_name, teacher_option
from open_notebook.domain.transformation import (
    RETIRED_STUDY_GUIDE,
    DefaultPrompts,
    Transformation,
)""")
    replace(root, transforms, "            for transformation in transformations\n",
            "            for transformation in transformations\n            if transformation.id != RETIRED_STUDY_GUIDE and teacher_option(transformation)\n")
    replace(root, "api/models.py", "class TransformationResponse(BaseModel):\n",
            "class TransformationResponse(BaseModel):\n    moodle_kind: Optional[str] = None\n")
    replace(root, transforms, "        name=transformation.name,",
            "        name=transformation.name,\n        moodle_kind=builtin_name(transformation),")
    replace(root / "frontend", "src/lib/types/transformations.ts", "export interface Transformation {",
            "export interface Transformation {\n  moodle_kind?: string | null")
    front = root / "frontend"
    for component in ("MoodleAssistant.tsx", "MoodleToolPicker.tsx", "MoodleSourceOutline.tsx", "MoodleMindMap.tsx", "MoodleStudyOutput.tsx", "MoodleStudyOutput.test.tsx"):
        (front / "src/components/sources" / component).write_bytes((OVERLAY / component).read_bytes())
    source = "src/components/sources/SourceDetailContent.tsx"
    replace(front, source, "import { MoodleQuiz, quizTransformation }",
            "import { previewQuestion, insightTitle } from './MoodleStudyOutput'\nimport { MoodleQuiz, quizTransformation }")
    replace(front, source, "{insight.insight_type}", "{insightTitle(insight.insight_type, language)}")
    replace(front, source, "{markdownPreview(insight.content, 180)}",
            "{previewQuestion(insight.content) ?? markdownPreview(insight.content, 180)}")
    insight = "src/components/sources/SourceInsightDialog.tsx"
    replace(front, insight, "import {MarkdownRenderer}",
            "import { MoodleStudyOutput, insightTitle } from './MoodleStudyOutput'\nimport {MarkdownRenderer}")
    replace(front, insight, "  const { t } = useTranslation()\n  const { openModal }",
            "  const { t, language } = useTranslation()\n  const { openModal }")
    replace(front, insight, "{displayInsight.insight_type}", "{insightTitle(displayInsight.insight_type, language)}")
    replace(front, insight, """              <MarkdownRenderer onReferenceClick={handleReferenceClick}>
                {displayInsight.content}
              </MarkdownRenderer>""", """              <MoodleStudyOutput key={displayInsight.id} content={displayInsight.content ?? ''}>
                <MarkdownRenderer onReferenceClick={handleReferenceClick}>
                  {displayInsight.content}
                </MarkdownRenderer>
              </MoodleStudyOutput>""")
    note = "src/app/(dashboard)/notebooks/components/NoteEditorDialog.tsx"
    replace(front, note, "import { MarkdownEditor }",
            "import { MoodleStudyOutput } from '@/components/sources/MoodleStudyOutput'\nimport { MarkdownEditor }")
    replace(front, note, "                    <MarkdownEditor\n", """                    <>
                    <MoodleStudyOutput content={field.value ?? ''} />
                    <MarkdownEditor
""")
    replace(front, note, "                    />\n                  )}\n                />\n                {errors.content",
            "                    />\n                    </>\n                  )}\n                />\n                {errors.content")
    graph = "open_notebook/graphs/transformation.py"
    replace(root, graph, "from open_notebook.utils import clean_thinking_content",
            "from open_notebook.graphs import moodle_catalog, moodle_evidence, moodle_mind_map, moodle_study\nfrom open_notebook.utils import clean_thinking_content")
    replace(root, graph, "        system_prompt = Prompter(", '''        passages = None
        builtin = moodle_catalog.builtin_name(transformation)
        kind = getattr(transformation, "id", None)
        if builtin == moodle_study.REFLECTIONS:
            kind = builtin
        elif builtin in moodle_catalog.FORMATS:
            instructions += "\\n" + moodle_catalog.FORMATS[builtin]
        if kind == moodle_mind_map.MIND_MAP_ID or kind in moodle_study.FORMATS:
            passages = moodle_evidence.segments(str(content))
            content = "\\n".join(f"Segment {i}: {part.text}" for i, part in enumerate(passages, 1))
            instructions += moodle_study.FORMATS.get(kind, moodle_mind_map.FORMAT)

        system_prompt = Prompter(''')
    replace(root, graph, "        if source:\n            await source.add_insight", """        if passages:
            if kind == moodle_mind_map.MIND_MAP_ID:
                try:
                    cleaned_content = moodle_mind_map.outline(cleaned_content, passages)
                except IncompleteGenerationError as error:
                    # One bounded retry of an invalid draft. Never store a partial tree.
                    retry = await chain.ainvoke([*payload, HumanMessage(content=(
                        f"{error} Return a smaller complete JSON map. Use only directly quoted facts "
                        "and omit uncertain labels. Include at most three branches with two children each."
                    ))])
                    if any(retry.response_metadata.get(key) in ("length", "max_tokens")
                           for key in ("finish_reason", "stop_reason", "done_reason")):
                        raise IncompleteGenerationError("The replacement map was truncated.") from error
                    replacement = clean_thinking_content(extract_text_content(retry.content))
                    cleaned_content = moodle_mind_map.outline(replacement, passages)
            else:
                cleaned_content = moodle_study.render(kind, cleaned_content, passages)
        elif transformation.prompt in moodle_evidence.STUDY_PROMPTS:
            moodle_evidence.check_locations(content_str, cleaned_content)

        if source:
            await source.add_insight""")


def install_recovery(root: Path) -> None:
    front = root / "frontend"
    sources = "api/routers/sources.py"
    replace(root, sources, "def _write_uploaded_file(filename: str, content: bytes)", "def _write_uploaded_file(filename: str, content)")
    replace(root, sources, "            f.write(content)", """            import shutil
            shutil.copyfileobj(content, f, length=1024 * 1024)""")
    replace(root, sources, """    content = await upload_file.read()
    return await asyncio.to_thread(_write_uploaded_file, upload_file.filename, content)""", """    if upload_file.size is not None and upload_file.size > 512 * 1024**2:
        raise HTTPException(status_code=413, detail="File exceeds 512 MiB")
    await upload_file.seek(0)
    return await asyncio.to_thread(_write_uploaded_file, upload_file.filename, upload_file.file)""")
    replace(front, "src/lib/upload-limits.ts", "PROXY_MAX_UPLOAD_MB = 100", "PROXY_MAX_UPLOAD_MB = 512")
    proxy_test = "src/lib/upload-proxy.test.ts"
    replace(front, proxy_test, "150 * 1024 * 1024", "513 * 1024 * 1024")
    replace(front, proxy_test, "PROXY_MAX_UPLOAD_MB).toBe(100)", "PROXY_MAX_UPLOAD_MB).toBe(512)")
    replace(front, proxy_test, "PROXY_MAX_UPLOAD_BYTES).toBe(100 *", "PROXY_MAX_UPLOAD_BYTES).toBe(512 *")
    replace(front, "src/lib/hooks/use-sources.ts", "    queryFn: () => sourcesApi.get(id),", """    queryFn: () => sourcesApi.get(id),
    refetchInterval: query => ['new', 'queued', 'running', 'pending', 'processing'].includes(
      query.state.data?.status ?? ''
    ) ? 5000 : false,""")
    replace(front, "src/lib/types/api.ts", "export interface CreateSourceRequest {", """export interface CreateSourceRequest {
  uploadProgress?: (percent: number) => void""")
    replace(front, "src/lib/api/sources.ts", "('/sources', formData)", """('/sources', formData, {
      onUploadProgress: ({ loaded, total }) => {
        if (total) data.uploadProgress?.(Math.min(100, Math.floor(100 * loaded / total)))
      },
    })""")
    dialog = "src/components/sources/AddSourceDialog.tsx"
    replace(front, dialog, "  const createSource = useCreateSource()", """  const createSource = useCreateSource()
  const [uploaded, setUploaded] = useState<number | null>(null)""")
    replace(front, dialog, "      requestWithFile.file = file\n    }", """      requestWithFile.file = file
      requestWithFile.uploadProgress = setUploaded
    }""")
    replace(front, dialog, "      setProcessing(true)", "      setUploaded(null)\n      setProcessing(true)")
    replace(front, dialog, "            {batchProgress && (", """            {uploaded !== null && !batchProgress && (
              <div role="status" className="space-y-2">
                <progress value={uploaded} max={100} className="w-full" />
                <p>{uploaded < 100 ? uploaded + '%' : t('sources.statusProcessing')}</p>
              </div>
            )}
            {batchProgress && (""")
    detail = "src/components/sources/SourceDetailContent.tsx"
    replace(front, detail, "import { useSource, useUpdateSource", "import { useSource, useRetrySource, useUpdateSource")
    replace(front, detail, "  const [selectedTransformation,", "  const retrySource = useRetrySource()\n  const [selectedTransformation,")
    replace(front, detail, "        </Alert>\n      )}\n\n      {/* Tabs Content */}", """          <Button type="button" variant="outline" disabled={retrySource.isPending}
            onClick={() => retrySource.mutate(sourceId)}>{t('sources.retryProcessing')}</Button>
        </Alert>
      )}

      {/* Tabs Content */}""")
    replace(front, detail, "                  {!quizSelected && selectedTransformation !== assistantTool && <Button",
            """                  {!quizSelected && selectedTransformation && selectedTransformation !== assistantTool && !source.full_text?.trim() &&
                    <p role="status" className="text-sm">{source.status === 'failed' ? t('sources.statusFailedDesc') : t('sources.statusProcessing')}</p>}
                  {!quizSelected && selectedTransformation !== assistantTool && <Button""")
    replace(front, detail, "                        {t('common.create')}","""                        {t('common.create')} {transformations.find(item => item.id === selectedTransformation)?.title}""")


def disable_podcast_launch(front: Path) -> None:
    palette = "src/components/common/CommandPalette.tsx"
    replace_section(front, palette, "  { name: t('navigation.podcasts')", "\n", "")
    replace(front, palette, "  Mic,\n", "")
    sidebar = "src/components/layout/AppSidebar.tsx"
    replace(front, sidebar, "                  const isActive = item.href === activeHref", """                  if (item.href === '/podcasts') {
                    const label = item.name + ' · ' + t('podcasts.comingSoon')
                    return (
                      <Button key={item.href} type="button" disabled variant="ghost" title={label}
                        aria-label={label} className={cn('w-full gap-2 text-[13px]', isCollapsed ? 'justify-center px-2' : 'justify-start')}>
                        <item.icon className={cn('size-4 shrink-0', item.iconClass)} />
                        {!isCollapsed && <>
                          <span>{item.name}</span>
                          <span className="ms-auto rounded-full bg-muted px-2 py-0.5 text-xs">{t('podcasts.comingSoon')}</span>
                        </>}
                      </Button>
                    )
                  }
                  const isActive = item.href === activeHref""")


def install_course_navigation(front: Path) -> None:
    disable_podcast_launch(front)
    sidebar = "src/components/layout/AppSidebar.tsx"
    palette = "src/components/common/CommandPalette.tsx"
    for name in (sidebar, palette):
        replace_section(front, name, "{ name: t('navigation.askAndSearch')", "\n", "")
        replace(front, name, "  Search,\n", "")
    replace(front, palette, "  MessageCircleQuestion,\n", "")
    replace_section(front, palette, "  const handleSearch =", "  const handleCreate =", "")
    replace_section(front, palette, "  // Check if query", "  return (\n    <CommandDialog", "")
    replace_section(front, palette, "        {/* Search/Ask - show FIRST", "        {/* Navigation", "")
    replace_section(front, palette, "        {/* Search/Ask - show at bottom", "      </CommandList>", "")
    replace(front, palette, "t('searchPage.enterSearchPlaceholder')", "t('common.quickActions')")
    (front / "src/app/(dashboard)/search/page.tsx").write_text(
        "import { redirect } from 'next/navigation'\nexport default function Search() { return redirect('/notebooks') }\n",
        encoding="utf-8")
    (front / "src/app/(dashboard)/search/page.test.tsx").write_text("""import { expect, test, vi } from 'vitest'
import { redirect } from 'next/navigation'
import Search from './page'

vi.mock('next/navigation', () => ({ redirect: vi.fn() }))
test('old search links go to notebooks', () => {
  Search()
  expect(redirect).toHaveBeenCalledWith('/notebooks')
})
""", encoding="utf-8")
    page = "src/app/(dashboard)/notebooks/page.tsx"
    replace(front, page, "import { AppShell }",
            "import { MoodleCourseTools, useMoodleFileReferences } from '@/components/sources/MoodleFiles'\nimport { AppShell }")
    install_file_counts(front)


def install_file_counts(front: Path) -> None:
    page = "src/app/(dashboard)/notebooks/page.tsx"
    replace(front, page, "  const normalizedQuery =", """  const courseFiles = useMoodleFileReferences()
  const counts = new Map<string, number>()
  for (const file of courseFiles.data?.files ?? []) {
    counts.set(file.notebook, (counts.get(file.notebook) ?? 0) + 1)
  }
  const withFiles = <T extends { id: string; source_count: number }>(book: T) => ({
    ...book, source_count: book.source_count + (counts.get(book.id) ?? 0),
  })
  const normalizedQuery =""")
    for group in ("filteredActive", "filteredArchived"):
        replace(front, page, "notebooks={" + group + "}", "notebooks={" + group + "?.map(withFiles)}")
    replace(front, page, "          {!isSearching && <RecentlyViewed />}",
            "          <MoodleCourseTools result={courseFiles} />\n          {!isSearching && <RecentlyViewed />}")


def install_notebook_workspace(front: Path) -> None:
    """Keep creation notebook-scoped and launch tools only on explicit selection."""
    transforms = "src/app/(dashboard)/transformations/page.tsx"
    replace_section(front, transforms, "import { useState }", "import { AppShell }",
                    "import { WorkspaceGuide } from '@/components/layout/MoodleWorkspace'\n")
    for line in ("import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'",
                 "import { TransformationPlayground } from './components/TransformationPlayground'",
                 "import { Transformation } from '@/lib/types/transformations'"):
        replace(front, transforms, line + "\n", "")
    replace(front, transforms, "Wand2, Play, RefreshCw", "RefreshCw")
    replace_section(front, transforms, "  const [activeTab,", "  const { data: transformations", "")
    replace_section(front, transforms, "  const handlePlayground =", "  return (", "")
    replace_section(front, transforms, "        <Tabs value=", "        </Tabs>", """        <div className="space-y-6">
          <WorkspaceGuide inline />
          <DefaultPromptEditor />
          <TransformationsList transformations={transformations} isLoading={isLoading} />
        </div>
""")
    replace(front, transforms, "        </Tabs>\n", "")
    sidebar = "src/components/layout/AppSidebar.tsx"
    replace_section(front, sidebar, "  {\n    title: t('navigation.collect')", "  {\n    title: t('navigation.process')", "")
    replace_section(front, sidebar, "            <DropdownMenu open={createMenuOpen}", "          </div>}", """            <Button className="w-full gap-2" size="sm" onClick={openNotebookDialog}
              aria-label={t('notebooks.newNotebook')} title={t('notebooks.newNotebook')}>
              <Plus className="size-4 shrink-0" />
              {!isCollapsed && t('notebooks.newNotebook')}
            </Button>
""")
    replace_section(front, sidebar, "  const handleCreateSelection =", "  return (", "")
    replace_section(front, sidebar, "import {\n  DropdownMenu,", "import { LanguageToggle }", "")
    replace(front, sidebar, "  const [createMenuOpen, setCreateMenuOpen] = useState(false)\n", "")
    replace(front, sidebar, "type CreateTarget = 'source' | 'notebook'\n", "")
    palette = "src/components/common/CommandPalette.tsx"
    for marker in ("  { name: t('navigation.sources')", "  { name: t('common.newSource')"):
        replace_section(front, palette, marker, "\n", "")
    replace(front, palette, "      if (action === 'source') openSourceDialog()\n      else if", "      if")
    replace(front, palette, "[handleSelect, openSourceDialog, openNotebookDialog]", "[handleSelect, openNotebookDialog]")
    for name in (sidebar, palette):
        replace(front, name, "const { openSourceDialog, openNotebookDialog }", "const { openNotebookDialog }")
    dialogs = front / "src/lib/hooks/use-create-dialogs.tsx"
    dialogs.write_text("".join(line for line in dialogs.read_text(encoding="utf-8").splitlines(True)
                               if not any(key in line for key in ("AddSourceDialog", "openSourceDialog", "sourceDialogOpen"))), encoding="utf-8")
    (front / "src/app/(dashboard)/sources/page.tsx").write_text(
        "import { redirect } from 'next/navigation'\nexport default function Sources() { redirect('/notebooks') }\n", encoding="utf-8")
    recent = "src/app/(dashboard)/notebooks/components/RecentlyViewed.tsx"
    replace(front, recent, "queryFn: () => notebooksApi.recentlyViewed(limit),",
            "queryFn: () => notebooksApi.recentlyViewed(limit),\n    select: rows => rows.filter(item => item.type === 'notebook'),")
    create = "src/components/notebooks/CreateNotebookDialog.tsx"
    replace(front, create, "import { useCreateNotebook }", "import { useRouter } from 'next/navigation'\nimport { useCreateNotebook }")
    replace(front, create, "  const createNotebook = useCreateNotebook()", "  const createNotebook = useCreateNotebook()\n  const router = useRouter()")
    replace(front, create, "    await createNotebook.mutateAsync(data)\n    closeDialog()", """    const book = await createNotebook.mutateAsync(data)
    closeDialog()
    router.push('/notebooks/' + encodeURIComponent(book.id))""")

    dialog = "src/components/sources/AddSourceDialog.tsx"
    replace_section(front, dialog, "  const [selectedNotebooks,", "  // Batch-specific state", "")
    replace_section(front, dialog, "  const { data: notebooks =", "  const { data: settings }", "")
    replace_section(front, dialog, "  // Initialize form values", "  // Cleanup effect", """  useEffect(() => {
    if (settings) reset({ notebooks: defaultNotebookId ? [defaultNotebookId] : [],
      embed: settings.default_embedding_option === 'always', async_processing: true, transformations: [] })
  }, [settings, defaultNotebookId, reset])

""")
    replace_section(front, dialog, "  // Selection handlers", "  // Single source submission", "")
    replace_section(front, dialog, "    // Reset to default transformations", "    onOpenChange(false)", "")
    replace_section(front, dialog, "            {currentStep === 2 && (", "              <ProcessingStep", "            {currentStep === 2 && (\n")
    replace_section(front, dialog, "                transformations={transformations}", "                settings={settings}", "")
    replace_section(front, dialog, "    { number: 2, title:", "title: t('navigation.process')", "    { number: 2, ")
    path = front / dialog
    code = path.read_text(encoding="utf-8")
    code = "".join(line for line in code.splitlines(True) if not any(key in line for key in (
        "import { NotebooksStep", "import { useNotebooks", "import { importDefaults", "import { useTransformations",
        "setSelectedNotebooks(", "      case 3:")))
    code = code.replace("currentStep < 3", "currentStep < 2").replace("notebooks: selectedNotebooks", "notebooks: defaultNotebookId ? [defaultNotebookId] : []")
    code = code.replace("transformations: selectedTransformations", "transformations: []").replace(" || settings?.default_embedding_option === 'ask'", "")
    path.write_text(code, encoding="utf-8")
    replace(front, dialog, "  // Processing view", "  if (!defaultNotebookId) return null\n\n  // Processing view")
    step = "src/components/sources/steps/ProcessingStep.tsx"
    replace_section(front, step, "  transformations: Transformation[]", "  settings?:", "")
    replace_section(front, step, "  transformations,\n", "  settings\n", "")
    replace_section(front, step, "      <FormSection\n        title={\u0060", "      <FormSection\n        title={t('navigation.settings')}", "")
    replace(front, step, "  const { t, language }", "  const { t }")
    for line in ('import { MoodleToolPicker } from "../MoodleToolPicker"\n', 'import { Transformation } from "@/lib/types/transformations"\n'):
        replace(front, step, line, "")

    page = "src/app/(dashboard)/sources/[id]/page.tsx"
    replace(front, page, "import { useRouter, useParams }", """import { useTranslation } from '@/lib/hooks/use-translation'
import { useRouter, useParams, useSearchParams }""")
    replace(front, page, "  const router = useRouter()", """  const router = useRouter()
  const { t } = useTranslation()
  const query = useSearchParams()
  const book = query.get('book')
  const target = book && /^notebook:[a-zA-Z0-9_-]+$/.test(book) ? '/notebooks/' + encodeURIComponent(book) : null""")
    replace(front, page, "    router.push(returnPath)", "    router.push(target || (returnPath.startsWith('/notebooks/') ? returnPath : '/notebooks'))")
    replace(front, page, "  }, [navigation, router])", "  }, [navigation, router, target])")
    replace(front, page, "{navigation.getReturnLabel()}", "{t('navigation.notebooks')}")
    replace(front, page, "            sourceId={sourceId}", "            sourceId={sourceId} initialTool={query.get('tool') ?? undefined}")
    source = "src/components/sources/SourceDetailContent.tsx"
    replace(front, source, "import { MoodleToolPicker }", "import { MoodleAssistant } from './MoodleAssistant'\nimport { assistantTool, MoodleToolPicker }")
    replace(front, source, "interface SourceDetailContentProps {", "interface SourceDetailContentProps {\n  initialTool?: string")
    replace(front, source, "  showChatButton = false,", "  initialTool,\n  showChatButton = false,")
    replace(front, source, "setSelectedTransformation] = useState<string>('')", "setSelectedTransformation] = useState<string>(initialTool ?? '')")
    replace(front, source, 'defaultValue="content"', 'defaultValue={initialTool !== undefined ? "insights" : "content"}')
    replace(front, source, "{!quizSelected && <Button", "{!quizSelected && selectedTransformation !== assistantTool && <Button")
    replace(front, source, "disabled={!selectedTransformation || creatingInsight}",
            "disabled={!source.notebooks?.length || !source.full_text?.trim() || !transformations.some(item => item.id === selectedTransformation && !item.quiz_profile) || creatingInsight}")
    replace(front, source, "                {quizSelected && <div", """                {selectedTransformation === assistantTool && <MoodleAssistant books={source.notebooks ?? []} language={language} />}
                {quizSelected && <div""")
    replace(front, source, "['new', 'queued', 'running', 'failed'].includes(source.status", "['new', 'queued', 'running'].includes(source.status")


def install_inline_source(front: Path) -> None:
    """Share one source/chat layout between bookmarks and both notebook layouts."""
    src = front / 'src'
    detail = src / 'app/(dashboard)/sources/[id]/page.tsx'
    page = detail.read_text(encoding='utf8')
    body = page[page.index('  return (\n    <div className="moodle-source-page'):]
    imports = '\n'.join(line for line in page.splitlines() if line.startswith('import ') and
                        any(name in line for name in ('useTranslation', 'Button', 'ArrowLeft', 'useSourceChat', 'ChatPanel', 'SourceDetailContent')))
    shared = """'use client'

""" + imports + """

export function SourceWorkspace({ sourceId, initialTool, handleBack, selector }: {
  sourceId: string
  initialTool?: string
  handleBack: () => void
  selector?: React.ReactNode
}) {
  const { t } = useTranslation()
  const chat = useSourceChat(sourceId)
""" + body.replace("initialTool={query.get('tool') ?? undefined}", "initialTool={initialTool}").replace(
        'className="pt-6 pb-4 px-6"', 'className="flex flex-wrap items-center gap-3 p-4"').replace(
        'className="mb-4"', '').replace('</Button>', '</Button>\n        {selector}', 1)
    (src / 'components/sources/SourceWorkspace.tsx').write_text(shared, encoding='utf8')
    wrapper = page[:page.index(body)]
    for line in imports.splitlines():
        wrapper = wrapper.replace(line + '\n', '')
    wrapper = wrapper.replace("import { useCallback }", "import { SourceWorkspace } from '@/components/sources/SourceWorkspace'\nimport { useCallback }")
    wrapper = wrapper.replace('  const { t } = useTranslation()\n', '').replace('  // Initialize source chat\n  const chat = useSourceChat(sourceId)\n', '')
    detail.write_text(wrapper + """  return <SourceWorkspace key={sourceId} sourceId={sourceId} initialTool={query.get('tool') ?? undefined} handleBack={handleBack} />
}
""", encoding='utf8')
    column = 'src/app/(dashboard)/notebooks/components/SourcesColumn.tsx'
    replace(front, column, "import { useModalManager } from '@/lib/hooks/use-modal-manager'", '')
    replace(front, column, '  const { openModal } = useModalManager()', '')
    replace(front, column, "  sources?: SourceListResponse[]", "  onWorkspace: (id: string, transform: boolean) => void\n  sources?: SourceListResponse[]")
    replace(front, column, "  sources,\n  isLoading,", "  onWorkspace,\n  sources,\n  isLoading,")
    replace(front, column, "openModal('source', sourceId)", "onWorkspace(sourceId, false)")
    replace(front, column, '<MoodleTransformations notebook=', '<MoodleTransformations onTransform={id => onWorkspace(id, true)} notebook=')
    book = 'src/app/(dashboard)/notebooks/[id]/page.tsx'
    replace(front, book, 'import { SourcesColumn }', "import { SourceWorkspace } from '@/components/sources/SourceWorkspace'\nimport { SourcesColumn }")
    replace(front, book, '  const { t } = useTranslation()', """  const { t } = useTranslation()
  const [workspace, setWorkspace] = useState<{ id: string; transform: boolean } | null>(null)
  const openWorkspace = (id: string, transform: boolean) => setWorkspace({ id, transform })""")
    replace(front, book, '  return (\n    <AppShell>\n', """  if (workspace && sources?.some(item => item.id === workspace.id)) {
    return <SourceWorkspace key={workspace.id} sourceId={workspace.id}
      initialTool={workspace.transform ? '' : undefined} handleBack={() => setWorkspace(null)}
      selector={sources.length > 1 && <select aria-label={t('navigation.sources')}
        className="max-w-full truncate rounded-md border bg-background px-3 py-2 text-sm sm:max-w-sm"
        value={workspace.id} onChange={event => openWorkspace(event.target.value, true)}>
        {sources.map(item => <option key={item.id} value={item.id}>{item.title || item.id}</option>)}
      </select>} />
  }

  return (
    <AppShell>
""")
    path = front / book
    code = path.read_text(encoding='utf8')
    tests = src / 'app/(dashboard)/notebooks/components/SourcesColumn.test.tsx'
    tests.write_text(tests.read_text(encoding='utf8').replace('<SourcesColumn', '<SourcesColumn onWorkspace={vi.fn()}'), encoding='utf8')
    assert code.count('<SourcesColumn\n') == 2
    path.write_text(code.replace('<SourcesColumn\n', '<SourcesColumn onWorkspace={openWorkspace}\n'), encoding='utf8')


def install_study_recovery(root: Path) -> None:
    graph = "open_notebook/graphs/transformation.py"
    replace(root, graph, "from ai_prompter import Prompter", "from loguru import logger\nfrom ai_prompter import Prompter")
    replace_section(root, graph, "        response = await chain.ainvoke(payload)",
                    "        if source:\n            await source.add_insight", '''        if (type(chain).__module__.startswith("langchain_openai.")
                and getattr(chain, "model_name", "") == "gemini-4-hydrogen"):
            chain = chain.bind(reasoning_effort="low")

        async def generate(messages):
            response = await chain.ainvoke(messages)
            if any(str(response.response_metadata.get(key, "")).lower() in ("length", "max_tokens")
                   for key in ("finish_reason", "stop_reason", "done_reason")):
                raise IncompleteGenerationError("The model reached its generation limit before completing the transformation.")
            result = clean_thinking_content(extract_text_content(response.content))
            if not result.strip():
                raise IncompleteGenerationError("The model returned no usable text.")
            if passages:
                if kind == moodle_mind_map.MIND_MAP_ID:
                    return moodle_mind_map.outline(result, passages)
                return moodle_study.render(kind, result, passages)
            if transformation.prompt in moodle_evidence.STUDY_PROMPTS:
                moodle_evidence.check_locations(content_str, result)
            return result

        try:
            cleaned_content = await generate(payload)
        except IncompleteGenerationError:
            if not passages:
                raise
            # One smaller draft, validated from scratch. Never save a partial result.
            logger.info("Retrying incomplete structured transformation {}", kind)
            retry = SystemMessage(content=system_prompt + """
The prior draft failed validation. Return only complete JSON in the required schema.
Use at most two key ideas, one child per branch at most. Use short, distinct labels
and one short sentence per field. Copy quotes exactly from one numbered segment
with its original digits and punctuation. Omit unsupported facts and numbers.""")
            cleaned_content = await generate([retry, payload[1]])

''')


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("source", type=Path, help="Git checkout or local mirror of Open Notebook")
    parser.add_argument("output", type=Path, help="New directory for the container build context")
    args = parser.parse_args()
    args.output.mkdir(parents=True, exist_ok=False)
    with subprocess.Popen(["git", "-C", str(args.source), "archive", REVISION], stdout=subprocess.PIPE) as archive:
        assert archive.stdout is not None
        with tarfile.open(fileobj=archive.stdout, mode="r|") as stream:
            stream.extractall(args.output, filter="data")
        if archive.wait() != 0:
            raise SystemExit("Could not export the pinned Open Notebook revision")
    install_overlay(args.output)
    install_notebook_workspace(args.output / "frontend")
    install_course_navigation(args.output / "frontend")
    install_recovery(args.output)
    install_study_recovery(args.output)
    install_inline_source(args.output / "frontend")



if __name__ == "__main__":
    main()
