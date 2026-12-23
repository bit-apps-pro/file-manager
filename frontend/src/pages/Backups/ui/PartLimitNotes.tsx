import { __, sprintf } from '@common/helpers/i18nwrap'
import { type DriveService } from '@pages/Drives/DriveTypes'
import useFetchDrives from '@pages/Drives/data/useFetchDrives'
import { Typography } from 'antd'

const BYTES_PER_MB = 1048576

/** Notes for the connected drive services that cap the size of a backup part. */
export default function PartLimitNotes() {
  const { drives, services } = useFetchDrives()
  const used = new Set(drives.filter(drive => drive.status === 'connected').map(drive => drive.service))
  const capped = services.filter(
    (service): service is DriveService & { limits: { maxPartBytes: number } } =>
      used.has(service.id) && service.limits.maxPartBytes !== null
  )

  return (
    <>
      {capped.map(service => (
        <Typography.Paragraph key={service.id} type="secondary">
          {sprintf(
            __('%1$s drives use backup parts of at most %2$s MB.'),
            service.label,
            String(service.limits.maxPartBytes / BYTES_PER_MB)
          )}
        </Typography.Paragraph>
      ))}
    </>
  )
}
