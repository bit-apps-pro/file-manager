export type BackupJobStatus = 'running' | 'complete' | 'failed' | 'cancelled' | 'stalled'

export type BackupPhase = 'scan' | 'database' | 'files' | 'manifest' | 'done'

export interface BackupJob {
  id: string
  driveId: number
  status: BackupJobStatus
  phase: BackupPhase
  percent: number
  warningCount: number
  message: string
  startedAt: number
  updatedAt: number
  /** Lets the screen's calls through the site pause; null once the job ends. */
  pauseKey: string | null
}

export interface BackupDrive {
  id: number
  name: string
  status: string
}

export type PassphraseStatus = 'none' | 'set' | 'unreadable'

export interface BackupSettingsValue {
  partSizeMb: number
  skipPatterns: string[]
  encrypt: boolean
  passphraseStatus: PassphraseStatus
  encryptionAvailable: boolean
}

/** What the settings form sends: a passphrase only when a new one was typed, exactly as typed. */
export interface BackupSettingsPayload {
  partSizeMb: number
  skipPatterns: string[]
  encrypt: boolean
  passphrase?: string
  removePassphrase?: boolean
}

export interface BackupState {
  drives: BackupDrive[]
  settings: BackupSettingsValue
  job: BackupJob | null
}

export interface BackupFile {
  name: string
  size: number
}

export interface BackupSummary {
  id: string
  createdAt: string
  status: 'complete' | 'incomplete'
  size: number
  contents: Record<string, boolean> | null
  warningCount: number
  files: BackupFile[]
  format: number | null
  encrypted: boolean
}

export interface BackupStartPayload {
  driveId: number
  database: boolean
  files: boolean
  pauseSite: boolean
}

export type RestoreStatus =
  'running' | 'waiting' | 'complete' | 'failed' | 'cancelled' | 'undone' | 'stalled'

export type RestorePhase =
  'safety' | 'fetch' | 'import' | 'apply_files' | 'swap' | 'decide' | 'keep' | 'undo' | 'done'

export interface RestoreJob {
  id: string
  backupId: string
  driveId: number
  status: RestoreStatus
  phase: RestorePhase
  percent: number
  warningCount: number
  message: string
  safetyBackupId: string
  startedAt: number
  updatedAt: number
}

/** A restore step answer: the job, plus the key that lets the next step through the site pause. */
export interface RestoreStepAnswer extends RestoreJob {
  pauseKey: string | null
}

export interface RestoreRequest {
  driveId: number
  backupId: string
  createdAt: string
  size: number
  siteUrl: string
  requestedBy: number
  requestedAt: number
}

export interface RestoreState {
  job: RestoreJob | null
  request: RestoreRequest | null
  warnings: string[]
}

export interface RestorePreview {
  backup: {
    id: string
    createdAt: string
    size: number
    siteUrl: string
    wordpressVersion: string
    warningCount: number
  }
  signed: boolean
  sameSite: boolean
  encrypted: boolean
  passphraseFits: boolean | null
  contents: Record<string, boolean>
  defaults: { database: boolean; sources: string[]; safetyBackup: boolean; trustUnsigned: boolean }
  needsBytes: number
  freeBytes: number
  refusal: string | null
}

export interface RestoreTarget {
  driveId: number
  backupId: string
  fromRequest: boolean
}
