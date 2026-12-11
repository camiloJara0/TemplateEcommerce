import type { CreateShipmentPayload, ShipmentQuoteQuery, ShipmentStatusPayload } from '~/types/admin'
import type { TestConnectionResult } from './integraciones'

export function useAdminEnviosService() {
  const { request } = useApi()
  const shipmentStore = useShipmentStore()

  async function obtenerConfiguracion() {
    const res = await request<ShipmentConfig>('/admin/configuracion/envios')
    return res.data
  }

  async function actualizarConfiguracion(payload: { default_provider?: string; credentials?: Record<string, Record<string, string>> }) {
    const res = await request<ShipmentConfig>('/admin/configuracion/envios', {
      method: 'PUT',
      body: payload,
    })
    return res.data
  }

  async function probarProveedor(provider: string) {
    const res = await request<TestConnectionResult>('/admin/configuracion/envios/probar', {
      method: 'POST',
      body: { provider },
    })
    return res.data
  }

  return {
    listar: () => shipmentStore.loadAdminList(),
    crear: (payload: CreateShipmentPayload) => shipmentStore.adminCreate(payload),
    cotizar: (query: ShipmentQuoteQuery) => shipmentStore.quote(query),
    obtener: (id: number) => shipmentStore.loadAdminOne(id),
    cambiarEstado: (id: number, payload: ShipmentStatusPayload) =>
      shipmentStore.adminChangeStatus(id, payload),
    obtenerConfiguracion,
    actualizarConfiguracion,
    probarProveedor
  }
}

export interface ShipmentConfig {
  default_provider: string
  providers: Record<string, ShipmentConfigProvider>
}

export interface ShipmentConfigProvider {
  name: string
  configured: boolean
  is_default: boolean
  credentials_status: Record<string, boolean>
}