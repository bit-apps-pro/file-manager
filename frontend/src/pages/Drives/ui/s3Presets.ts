import { __ } from '@common/helpers/i18nwrap'

/** A starting point for the S3 fields of a known service; the user still checks the values. */
export interface S3Preset {
  id: string
  label: string
  endpoint: string
  region: string
  pathStyle: boolean
  hint: string
}

export const S3_PRESETS: S3Preset[] = [
  // https://docs.aws.amazon.com/general/latest/gr/s3.html (endpoint s3.{region}.amazonaws.com, region id like us-east-1)
  {
    id: 'aws',
    label: 'AWS S3',
    endpoint: 'https://s3.us-east-1.amazonaws.com',
    region: 'us-east-1',
    pathStyle: false,
    hint: __('Use the region of your bucket in the endpoint and in Region.')
  },
  // https://developers.cloudflare.com/r2/api/s3/api/ ("The API is available via the https://<ACCOUNT_ID>.r2.cloudflarestorage.com endpoint", region "auto")
  {
    id: 'r2',
    label: 'Cloudflare R2',
    endpoint: 'https://ACCOUNT_ID.r2.cloudflarestorage.com',
    region: 'auto',
    pathStyle: true,
    hint: __('Replace ACCOUNT_ID with the account ID from your Cloudflare dashboard.')
  },
  // https://docs.wasabi.com/docs/service-urls-for-wasabis-storage-regions (endpoint s3.{region}.wasabisys.com)
  {
    id: 'wasabi',
    label: 'Wasabi',
    endpoint: 'https://s3.us-east-1.wasabisys.com',
    region: 'us-east-1',
    pathStyle: false,
    hint: __('Use the region of your bucket in the endpoint and in Region.')
  },
  // https://www.backblaze.com/docs/cloud-storage-call-the-s3-compatible-api (endpoint s3.{region}.backblazeb2.com, example us-east-005)
  {
    id: 'b2',
    label: 'Backblaze B2',
    endpoint: 'https://s3.us-east-005.backblazeb2.com',
    region: 'us-east-005',
    pathStyle: false,
    hint: __('Copy the endpoint from your bucket details. The region is the part after "s3." in it.')
  },
  // https://docs.digitalocean.com/products/spaces/how-to/use-aws-sdks/ (endpoint {region}.digitaloceanspaces.com; "Setting us-east-1 doesn't reduce performance")
  {
    id: 'spaces',
    label: 'DigitalOcean Spaces',
    endpoint: 'https://nyc3.digitaloceanspaces.com',
    region: 'us-east-1',
    pathStyle: false,
    hint: __('Replace nyc3 with the datacenter of your Space. Keep us-east-1 as the region.')
  },
  // https://docs.min.io/aistor/reference/aistor-server/settings/site/ (MINIO_SITE_REGION; path-style is the default)
  {
    id: 'minio',
    label: 'MinIO / other',
    endpoint: '',
    region: 'us-east-1',
    pathStyle: true,
    hint: __('Enter the address of your own server. Use the region your server is set to.')
  }
]
