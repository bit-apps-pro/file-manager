import request from '@common/helpers/request'
import { useQuery } from '@tanstack/react-query'

import isLoginLost from './loginLost'
import usePageVisible, { HIDDEN_POLL_MS } from './usePageVisible'

interface JobState {
  job: { status: string } | null
}

/** Loads one job state from `action`, with the extra `headers` of each call; polls every 10 s while its job runs in a hidden tab, and tells when the login is gone. */
export default function useJobStateQuery<T extends JobState>(
  queryKey: string[],
  action: string,
  headers?: () => Record<string, string> | undefined
) {
  const visible = usePageVisible()
  const { data, isLoading } = useQuery({
    refetchOnWindowFocus: false,
    queryKey,
    queryFn: async () => request<T>({ action, method: 'GET', headers: headers?.() }),
    refetchInterval: query =>
      !visible && query.state.data?.data?.job?.status === 'running' ? HIDDEN_POLL_MS : false,
    refetchIntervalInBackground: true
  })

  return { state: data?.data, isLoading, visible, loginLost: isLoginLost(data ?? null) }
}
