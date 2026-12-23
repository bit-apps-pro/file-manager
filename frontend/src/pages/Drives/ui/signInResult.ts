import { __ } from '@common/helpers/i18nwrap'

export interface SignInNotice {
  type: 'success' | 'error'
  message: string
}

const DRIVES_HASH = '#/drives'

const NOTICES: Record<string, SignInNotice> = {
  ok: { type: 'success', message: __('Signed in. The drive is ready.') },
  bad_state: {
    type: 'error',
    message: __('The sign-in link is old or was already used. Start the sign-in again.')
  },
  denied: {
    type: 'error',
    message: __(
      'The service did not give access. Sign in again and allow access. For OneDrive, also check the tenant ID in the drive settings.'
    )
  },
  refused: {
    type: 'error',
    message: __(
      "The service refused the sign-in. Check the app's settings, then sign in again. For OneDrive, also check the tenant ID in the drive settings."
    )
  },
  exchange_failed: {
    type: 'error',
    message: __(
      'The service did not accept the sign-in. Check the client ID, client secret and redirect URL, then sign in again.'
    )
  },
  failed: {
    type: 'error',
    message: __(
      'The sign-in could not be saved. Try again in a moment. If it fails again, enter the client secret again.'
    )
  },
  forbidden: { type: 'error', message: __('You are not allowed to manage drives.') }
}

/** Reads the sign-in result the server put in the address (#/drives?signin=...) and returns its notice. */
export function readSignInNotice(): SignInNotice | null {
  const query = window.location.hash.split('?')[1] ?? ''
  const result = new URLSearchParams(query).get('signin') ?? ''

  return Object.hasOwn(NOTICES, result) ? NOTICES[result] : null
}

/** Removes the sign-in result from the address and keeps the Drives page. */
export function clearSignInQuery() {
  if (window.location.hash.includes('?')) {
    window.history.replaceState(
      null,
      '',
      `${window.location.pathname}${window.location.search}${DRIVES_HASH}`
    )
  }
}
