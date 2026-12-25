// Everything that makes the browser's Back/Forward buttons and the in-app "Back" links behave.
import { onBeforeUnmount } from 'vue'

// What each list looked like when it was left. Kept in memory only (searches can hold patient names),
// and emptied when someone signs out.
const memory = new Map()
let popping = false
let viaHistory = false

/** True when the current page was opened with Back or Forward, not by a link. */
export const openedFromHistory = () => viaHistory

export function installNav(router) {
  router.options.history.listen(() => { popping = true })
  router.afterEach((to, from, failure) => {
    if (!failure) viaHistory = popping
    popping = false
    if (to.name === 'login') memory.clear()
  })
}

/**
 * Brings back a list's search, filters and page when the user returns with Back/Forward.
 * get() returns what to keep ({ page, ...filters }); set(saved) puts the filters back.
 * Returns what was saved, or {} on a normal visit. Call it in setup, before the first load.
 */
export function usePageMemory(name, get, set) {
  const key = `${window.history.state?.position}|${window.location.pathname}|${name}`
  onBeforeUnmount(() => memory.set(key, get()))
  if (!viaHistory || !memory.has(key)) return {}
  const saved = memory.get(key)
  set?.(saved)
  return saved
}

const pathOf = (url) => String(url || '').split(/[?#]/)[0]
/** Did the user come here straight from this page? */
export const cameFrom = (path) => pathOf(window.history.state?.back) === pathOf(path)

/** Go to a parent page: step back if that is where the user came from (keeps its filters), otherwise open it. */
export function goBack(router, to, { any = false, replace = false } = {}) {
  if (cameFrom(to) || (any && window.history.state?.back)) return router.back()
  return replace ? router.replace(to) : router.push(to)
}

let shown = () => {}
/** The layout calls this when the next page has replaced the old one (after the fade). */
export const pageShown = () => shown()

/** On Back/Forward return to the old scroll position, once the page is tall enough again. */
export async function restoreScroll(router, to, saved) {
  if (!saved) return { top: 0 }
  const wait = (ms) => new Promise((r) => setTimeout(r, ms))
  await Promise.race([new Promise((r) => { shown = r }), wait(1500)]) // the old page fades out first
  for (let i = 0; i < 60 && document.documentElement.scrollHeight < saved.top + window.innerHeight; i++) await wait(50)
  return router.currentRoute.value.fullPath === to.fullPath ? saved : false
}
