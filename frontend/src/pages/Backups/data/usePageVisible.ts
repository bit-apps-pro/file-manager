import { useEffect, useState } from 'react'

/** How often a hidden tab asks for a running job, as the background run moves it without the browser. */
export const HIDDEN_POLL_MS = 10_000

/** Tells if the browser tab is visible, and follows changes. */
export default function usePageVisible(): boolean {
  const [visible, setVisible] = useState(() => document.visibilityState !== 'hidden')

  useEffect(() => {
    const onChange = () => setVisible(document.visibilityState !== 'hidden')
    document.addEventListener('visibilitychange', onChange)
    return () => document.removeEventListener('visibilitychange', onChange)
  }, [])

  return visible
}
