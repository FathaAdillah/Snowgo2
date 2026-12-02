import type { paths } from '@snowego/api-types'
import type { InventoryAction } from './useInventory'
import { procurementStages, procurementStatuses } from '~/utils/status'

export type BatchList = paths['/admin/procurement-batches']['get']['responses'][200]['content']['application/json']
export type BatchDetail = paths['/admin/procurement-batches/{number}']['get']['responses'][200]['content']['application/json']
export type Batch = BatchDetail['data']
export type EligibleList = paths['/admin/procurement-batches/eligible-items']['get']['responses'][200]['content']['application/json']
export type EligibleItem = EligibleList['data'][number]
export type BatchAction = InventoryAction
export const batchApi = '/api/v1/admin/procurement-batches'
export const batchStatuses: Record<string, string> = procurementStatuses
export const batchStages: Record<string, string> = procurementStages
export function useProcurement() {
  const { can } = useAdminAuth()
  return { may: (action: 'create' | 'stage' | 'receipt' | 'close') => can('procurement.batch.view') && (action === 'receipt' || can('procurement.batch.manage')) && can(`procurement.batch.${action}`) }
}
