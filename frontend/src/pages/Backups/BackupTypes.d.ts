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
}

export interface BackupDrive {
  id: number
  name: string
  status: string
}

export interface BackupSettingsValue {
  partSizeMb: number
  skipPatterns: string[]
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
}

export interface BackupStartPayload {
  driveId: number
  database: boolean
  files: boolean
  core: boolean
  wpConfig: boolean
  pauseSite: boolean
}
