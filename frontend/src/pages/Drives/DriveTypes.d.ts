export type DriveStatus = 'connected' | 'needs_reconnect' | 'disabled' | 'error'

export interface S3Settings {
  endpoint: string
  region: string
  bucket: string
  pathStyle: boolean
  prefix: string
  allowInsecure: boolean
}

export interface DriveSecrets {
  accessKey?: string
  secretKey?: string
}

export interface DriveAccessRules {
  roles: Record<string, string[]>
  users: Record<string, string[]>
  guest: { enabled: boolean; commands: string[] }
}

export interface Drive {
  id: number
  name: string
  service: 's3'
  status: DriveStatus
  settings: S3Settings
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
}

export interface DriveTestPayload {
  id?: number
  service: string
  settings: S3Settings
  secrets: DriveSecrets
}

export interface DriveSavePayload extends DriveTestPayload {
  name: string
  access: DriveAccessRules
}
