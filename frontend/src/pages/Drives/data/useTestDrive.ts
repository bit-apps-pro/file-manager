import request from '@common/helpers/request'
import { type DriveTestPayload } from '@pages/Drives/DriveTypes'
import { useMutation } from '@tanstack/react-query'

/** Tests a drive connection without saving it. */
export default function useTestDrive() {
  const { mutateAsync, isPending } = useMutation({
    mutationFn: async (payload: DriveTestPayload) =>
      request<{ ok: boolean }>({ action: 'drives/test', data: payload })
  })

  return { testDrive: mutateAsync, isTesting: isPending }
}
