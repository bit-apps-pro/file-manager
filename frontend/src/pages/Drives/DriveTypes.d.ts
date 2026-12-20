export type DriveStatus = 'connected' | 'needs_reconnect' | 'disabled' | 'error'

export interface S3Settings {
  endpoint: string
  region: string
  bucket: string
  pathStyle: boolean
  prefix: string
  allowInsecure: boolean
}

export type DriveSecrets = Record<string, string | undefined>

/** A folder of a sign-in drive; driveId is set for a Google shared drive and everything inside it. */
export interface DriveFolder {
  id: string
  name: string
  driveId?: string
}

/** The settings of any service; S3 keys are typed, and sign-in drives may carry a start folder and a status reason. */
export type DriveSettings = Partial<S3Settings> & {
  startFolder?: DriveFolder
  statusReason?: string
} & Record<string, unknown>

export interface DriveAccessRules {
  roles: Record<string, string[]>
  users: Record<string, string[]>
  guest: { enabled: boolean; commands: string[] }
}

export interface Drive {
  id: number
  name: string
  service: string
  status: DriveStatus
  settings: DriveSettings
  access: DriveAccessRules
  secretsSaved: boolean
  createdAt: string
  updatedAt: string
}

export type ServiceFieldType = 'text' | 'url' | 'select' | 'switch' | 'secret'

export interface ServiceField {
  name: string
  label: string
  type: ServiceFieldType
  required: boolean
  secret: boolean
  options: Record<string, string>
  help: string
}

export interface ServiceLimits {
  maxPartBytes: number | null
  maxFileBytes: number | null
  trash: boolean
}

export interface DriveService {
  id: string
  label: string
  kind: 'keys' | 'oauth'
  fields: ServiceField[]
  limits: ServiceLimits
  guide: string[]
}

export interface DriveUser {
  ID: number
  display_name: string
  user_login: string
}

export interface FetchDrivesType {
  drives: Drive[]
  services: DriveService[]
  roles: string[]
  commands: string[]
  users: DriveUser[]
  redirectUrl: string
}

export interface DriveTestPayload {
  id?: number
  service: string
  settings: DriveSettings
  secrets: DriveSecrets
}

export interface DriveSavePayload extends DriveTestPayload {
  name: string
  access: DriveAccessRules
  confirmStartFolder?: boolean
}
