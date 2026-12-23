import request from '@common/helpers/request'
import { useQuery } from '@tanstack/react-query'

export interface LogQueryType {
  searchKeyValue?: string
  pageNo: number
  limit: number
}

export type LoggedFileDetailsType = {
  path: string
  hash: string
}

export type LogDetailsType = {
  driver?: string
  service?: string
  drive?: string
  notes?: string[]
  files?: Array<LoggedFileDetailsType>
}

export type LogType = {
  id: number
  user_id: number
  command: string
  details: LogDetailsType
}

type FetchLogsType = {
  logs: Array<LogType>
  count: number
  current: number
  pages: number
}

export default function useFetchLogs(searchData: LogQueryType) {
  const queryId = `logs-${searchData.pageNo}`

  const { data, isLoading, isFetching, refetch } = useQuery({
    refetchOnWindowFocus: false,
    queryKey: ['all_logs', queryId],
    queryFn: async () => request<FetchLogsType>({ action: 'logs/all', data: searchData })
  })
  return {
    isLoading,
    refetch,
    isLogsFetching: isFetching,
    logs: data?.data?.logs ?? [],
    total: data?.data?.count ?? 0,
    current: data?.data?.current ?? 0,
    pages: data?.data?.pages ?? 0
  }
}
