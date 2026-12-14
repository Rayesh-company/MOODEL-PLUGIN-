export const moodlePrefix = process.env.NEXT_PUBLIC_MOODLE_PLUS_PREFIX ?? ''
const sitePath = moodlePrefix.split('/moodle-plus/courses/')[0]
export const moodleCourseId = moodlePrefix.split('/').at(-1) ?? ''
export const moodleExportsUrl = `${sitePath}/local/aiquizgen/moodleplus_export.php`
export const moodleOutputsUrl = `${sitePath}/local/aiquizgen/moodleplus_outputs.php`
export const moodleFilesUrl = `${sitePath}/local/aiquizgen/moodleplus_files.php`

export const moodleCourseUrl = `${sitePath}/course/view.php?id=${moodleCourseId}`
export const moodleLoginUrl = `${sitePath}/login/index.php`

export function isManagementRoute(path: string) {
  return /^\/(?:settings|transformations|advanced)(?:\/|$)/.test(path)
}
