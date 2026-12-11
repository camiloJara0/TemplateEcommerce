<script setup lang="ts">
import { storeToRefs } from 'pinia'
import { shippingStatusMeta } from '~/utils/orderStatus'
import type { ShippingStatus, Carrier } from '~/types/api'
import { useAdminEnviosService, type ShipmentConfig } from '~/composables/services/admin/envios'

definePageMeta({ layout: 'admin', middleware: ['auth'] })

const shipmentStore = useShipmentStore()
const { adminList, adminPagination, loading } = storeToRefs(shipmentStore)
const { request, showSuccess } = useApi()
const { date, currency } = useFormat()
const toast = useToast()
const enviosService = useAdminEnviosService()

const currentPage = ref(1)
const statusFilter = ref('#')
const carrierFilter = ref('#')
const tabs = [
  { slot: 'envios', label: 'Envios', icon: 'i-lucide-car' },
  { slot: 'proveedores', label: 'Proveedores', icon: 'i-lucide-credit-card' },
]

const showCreate = ref(false)
const newShipment = ref<{ order_id: number, carrier: Carrier }>({
  order_id: 0, carrier: 'servientrega'
})

const showStatus = ref(false)
const statusTarget = ref<{ id: number, current: ShippingStatus } | null>(null)
const newStatus = ref<ShippingStatus>('en_preparacion')

const showQuote = ref(false)
const quoteLoading = ref(false)
const quoteForm = ref({ order_id: undefined as number | undefined, weight: undefined as number | undefined, ciudad: '', pais: 'Colombia' })
const quoteResults = ref<Array<{ carrier: string, cost: number, days?: number, weight?: number, volumetric_weight?: number, zone?: string }>>([])

const showCancel = ref(false)
const cancelTarget = ref<number | null>(null)

const carrierOptions = [
  { label: 'Servientrega', value: 'servientrega' },
  { label: 'Coordinadora', value: 'coordinadora' },
  { label: 'DHL', value: 'dhl' },
  { label: 'FedEx', value: 'fedex' },
  { label: 'Interrapidísimo', value: 'interrapidisimo' }
]

const statusOptions = [
  { label: 'En preparación', value: 'en_preparacion' },
  { label: 'Despachado', value: 'despachado' },
  { label: 'En tránsito', value: 'en_transito' },
  { label: 'Entregado', value: 'entregado' }
]

// Credenciales por proveedor (loaded from DB, decrypted)
const config = ref<ShipmentConfig | null>(null)
const defaultProvider = ref('dhl')

const providerCredentials = ref<Record<string, Record<string, string>>>({})
const testingProvider = ref<string | null>(null)
const savingProvider = ref<string | null>(null)

const providerCredentialFields: Record<string, { key: string; label: string; type?: string; options?: string[] }[]> = {
  coordinadora: [
    { key: 'username', label: 'Usuario Web Service' },
    { key: 'password', label: 'Contraseña Web Service', type: 'password' },
    { key: 'account_code', label: 'Código de Cuenta' },
    { key: 'mode', label: 'Modo', type: 'select', options: ['sandbox', 'production'] },
  ],

  dhl: [
    { key: 'api_key', label: 'API Key' },
    { key: 'api_secret', label: 'API Secret', type: 'password' },
    { key: 'account_number', label: 'DHL Account Number' },
    { key: 'mode', label: 'Modo', type: 'select', options: ['sandbox', 'production'] },
  ],

  fedex: [
    { key: 'client_id', label: 'Client ID (API Key)' },
    { key: 'client_secret', label: 'Client Secret', type: 'password' },
    { key: 'account_number', label: 'FedEx Account Number' },
    { key: 'mode', label: 'Modo', type: 'select', options: ['sandbox', 'production'] },
  ],

  interrapidisimo: [
    { key: 'username', label: 'Usuario API' },
    { key: 'password', label: 'Contraseña API', type: 'password' },
    { key: 'client_code', label: 'Código Cliente' },
    { key: 'mode', label: 'Modo', type: 'select', options: ['sandbox', 'production'] },
  ],

  servientrega: [
    { key: 'username', label: 'Usuario Web Service' },
    { key: 'password', label: 'Contraseña Web Service', type: 'password' },
    { key: 'client_id', label: 'Código Cliente' },
    { key: 'mode', label: 'Modo', type: 'select', options: ['sandbox', 'production'] },
  ],
}

const providerLabels: Record<string, string> = {
  coordinadora: 'Coordinadora',
  dhl: 'DHL',
  fedex: 'FedEx',
  interrapidismo: 'Interrapidisimo',
  servientrega: 'Servientrega',
}

const providerIcons: Record<string, string> = {
  coordinadora: 'i-lucide-package',
  dhl: 'i-lucide-truck',
  fedex: 'i-lucide-plane',
  interrapidisimo: 'i-lucide-route',
  servientrega: 'i-lucide-box',
}

const providerDescriptions: Record<string, string> = {
  coordinadora: 'Empresa colombiana especializada en mensajería, transporte de paquetes y logística nacional.',
  dhl: 'Líder mundial en logística y envíos internacionales con cobertura en más de 220 países y territorios.',
  fedex: 'Compañía global de transporte expreso y logística, reconocida por sus envíos nacionales e internacionales.',
  interrapidisimo: 'Empresa colombiana de mensajería y transporte con amplia cobertura nacional para documentos y paquetes.',
  servientrega: 'Red logística colombiana que ofrece servicios de mensajería, paquetería, distribución y comercio electrónico.',
}

const saving = ref(false)
const expandedCredentials = ref<Record<string, boolean>>({})

async function saveDefaultProvider() {
  saving.value = true
  try {
    await enviosService.actualizarConfiguracion({ default_provider: defaultProvider.value })
    toast.add({ title: 'Proveedor predeterminado actualizado', color: 'success' })
  } finally {
    saving.value = false
  }
}

async function saveProviderCredentials(providerKey: string) {
  savingProvider.value = providerKey
  try {
    const creds = providerCredentials.value[providerKey] || {}
    await enviosService.actualizarConfiguracion({
      default_provider: defaultProvider.value,
      credentials: { [providerKey]: creds },
    })
    // Reload config to get updated status
    const data = await enviosService.obtenerConfiguracion()
    config.value = data
    toast.add({ title: `${providerLabels[providerKey]}: credenciales guardadas`, color: 'success' })
  } catch (e: any) {
    toast.add({ title: e?.data?.message || 'Error al guardar', color: 'error' })
  } finally {
    savingProvider.value = null
  }
}

async function testConnection(providerKey: string) {
  testingProvider.value = providerKey
  try {
    const result = await enviosService.probarProveedor(providerKey)
    toast.add({
      title: result.success ? 'Conexión exitosa' : 'Error de conexión',
      description: result.message,
      color: result.success ? 'success' : 'error',
    })
  } catch (e: any) {
    toast.add({
      title: 'Error de conexión',
      description: e?.data?.message || 'No se pudo probar la conexión',
      color: 'error',
    })
  } finally {
    testingProvider.value = null
  }
}

function updateCredential(providerKey: string, fieldKey: string, value: string) {
  if (!providerCredentials.value[providerKey]) {
    providerCredentials.value[providerKey] = {}
  }
  providerCredentials.value[providerKey][fieldKey] = value
}

async function loadPage(page = 1) {
  currentPage.value = page
  await shipmentStore.loadAdminList({
    status: statusFilter.value || undefined,
    carrier: carrierFilter.value || undefined,
    page
  })
}

async function submitCreate() {
  if (!newShipment.value.order_id) return
  await shipmentStore.adminCreate({ ...newShipment.value, address_id: 0 })
  showCreate.value = false
  newShipment.value = { order_id: 0, carrier: 'servientrega' }
}

function openStatus(shipment: NonNullable<typeof adminList.value>[number]) {
  statusTarget.value = { id: shipment.id, current: shipment.status }
  newStatus.value = shipment.status
  showStatus.value = true
}

async function submitStatus() {
  if (!statusTarget.value) return
  await shipmentStore.adminChangeStatus(statusTarget.value.id, { estado: newStatus.value })
  showStatus.value = false
}

function onTabChange(val: string | number) {
  const tab = String(val)
  if (tab === 'envios') { }
  if (tab === 'proveedores') { }
}

async function downloadLabel(shipment: NonNullable<typeof adminList.value>[number]) {
  try {
    await shipmentStore.adminDownloadLabel(shipment.id, shipment.tracking_number)
    showSuccess('Etiqueta descargada')
  } catch {
    toast.add({ title: 'Error', description: 'No se pudo descargar la etiqueta', color: 'error', icon: 'i-lucide-alert-circle' })
  }
}

function openCancel(id: number) {
  cancelTarget.value = id
  showCancel.value = true
}

async function submitCancel() {
  if (!cancelTarget.value) return
  await shipmentStore.adminCancel(cancelTarget.value)
  showCancel.value = false
  cancelTarget.value = null
}

async function submitQuote() {
  quoteLoading.value = true
  quoteResults.value = []
  try {
    const res = await request<unknown>('/admin/envios/cotizar', {
      query: {
        order_id: quoteForm.value.order_id || undefined,
        weight: quoteForm.value.weight || undefined,
        ciudad: quoteForm.value.ciudad || undefined,
        pais: quoteForm.value.pais || undefined
      }
    })
    const data = res.data
    quoteResults.value = Array.isArray(data) ? data as typeof quoteResults.value : [data as typeof quoteResults.value[number]]
  } catch {
    toast.add({ title: 'Error', description: 'No se pudo cotizar', color: 'error', icon: 'i-lucide-alert-circle' })
  } finally {
    quoteLoading.value = false
  }
}

onMounted(() => loadPage())

useSeoMeta({ title: 'Envíos — Admin' })
</script>

<template>
  <div class="space-y-6 animate-fade-up">
    <div class="page-header">
      <div>
        <h1 class="page-title">
          Envíos
        </h1>
        <p class="page-subtitle">
          {{ adminPagination?.total ?? adminList.length }} envíos
        </p>
      </div>
      <div class="flex gap-2">
        <UModal v-model:open="showQuote" :ui="{ content: 'glass-panel rounded-lg overflow-hidden' }">
          <UButton label="Cotizar" icon="i-lucide-calculator" color="neutral" variant="soft" size="sm"
            class="rounded-xl" />
          <template #header>
            <h3 class="font-semibold">
              Cotizar envío
            </h3>
          </template>
          <template #body>
            <div class="p-4 space-y-4">
              <UiBaseInput v-model.number="quoteForm.order_id" label="ID de pedido (opcional)" type="number" />
              <UiBaseInput v-model.number="quoteForm.weight" label="Peso manual (kg, si no hay pedido)" type="number"
                step="0.1" />
              <UiBaseInput v-model="quoteForm.ciudad" label="Ciudad destino" />
              <UiBaseInput v-model="quoteForm.pais" label="País" />
              <UiBaseButton block color="primary" label="Cotizar" :loading="quoteLoading" @click="submitQuote" />
              <ul v-if="quoteResults.length" class="space-y-2 text-sm">
                <li v-for="q in quoteResults" :key="q.carrier"
                  class="flex items-center justify-between border border-slate-200 dark:border-slate-800 rounded-xl px-3 py-2">
                  <div>
                    <p class="font-medium capitalize">
                      {{ q.carrier.replace(/_/g, ' ') }}
                    </p>
                    <p class="text-xs text-slate-500">
                      Peso facturable: {{ q.weight ?? '—' }} kg
                      <template v-if="q.volumetric_weight">
                        · vol. {{ q.volumetric_weight }} kg
                      </template>
                      <template v-if="q.zone">
                        · {{ q.zone }}
                      </template>
                    </p>
                  </div>
                  <div class="text-right">
                    <p class="font-semibold tabular-nums">
                      {{ currency(q.cost) }}
                    </p>
                    <p v-if="q.days" class="text-xs text-slate-500">
                      {{ q.days }} días
                    </p>
                  </div>
                </li>
              </ul>
            </div>
          </template>
        </UModal>

        <UModal v-model:open="showCreate" :ui="{ content: 'glass-panel rounded-lg overflow-hidden' }">
          <UButton label="Nuevo envío" icon="i-lucide-plus" color="primary" size="sm" class="rounded-xl" />
          <template #header>
            <h3 class="font-semibold">
              Crear envío
            </h3>
          </template>
          <template #body>
            <div class="p-4 space-y-4">
              <p class="text-sm text-slate-500">
                El peso y costo se calculan automáticamente desde los productos del pedido.
              </p>
              <UiBaseInput v-model.number="newShipment.order_id" label="ID de pedido" type="number" />
              <UiBaseSelect v-model="newShipment.carrier" label="Transportadora" :items="carrierOptions" />
              <UiBaseButton block color="primary" label="Crear envío" @click="submitCreate" />
            </div>
          </template>
        </UModal>
      </div>
    </div>

    <UTabs :items="tabs" variant="link" @update:model-value="onTabChange">
      <template #envios>
        <div class="surface p-4 flex flex-wrap gap-3 mb-4">
          <USelect v-model="statusFilter" :items="[
            { label: 'Todos los estados', value: '#' },
            ...statusOptions
          ]" class="w-48" @update:model-value="loadPage(1)" />
          <USelect v-model="carrierFilter" :items="[
            { label: 'Todas las transportadoras', value: '#' },
            ...carrierOptions
          ]" class="w-48" @update:model-value="loadPage(1)" />
        </div>

        <DashboardDataTable :columns="[
          { key: 'id', label: 'ID' },
          { key: 'order_id', label: 'Pedido' },
          { key: 'carrier', label: 'Transportadora' },
          { key: 'tracking_number', label: 'Tracking' },
          { key: 'weight', label: 'Peso' },
          { key: 'cost', label: 'Costo' },
          { key: 'status', label: 'Estado' },
          { key: 'created_at', label: 'Fecha' }
        ]" :rows="adminList" :loading="loading" empty-title="Sin envíos" empty-description="Crea el primer envío.">
          <template #cell-id="{ row }">
            <span class="font-mono tabular-nums">#{{ (row as any).id }}</span>
          </template>
          <template #cell-order_id="{ row }">
            <span class="font-mono tabular-nums">#{{ (row as any).order_id }}</span>
          </template>
          <template #cell-tracking_number="{ row }">
            <code v-if="(row as any).tracking_number"
              class="font-mono text-xs text-slate-500">{{ (row as any).tracking_number }}</code>
            <span v-else class="text-slate-400">—</span>
          </template>
          <template #cell-weight="{ row }">
            <span v-if="(row as any).weight" class="tabular-nums text-sm">{{ (row as any).weight }} kg</span>
            <span v-else class="text-slate-400">—</span>
          </template>
          <template #cell-cost="{ row }">
            <span v-if="(row as any).cost != null" class="tabular-nums text-sm font-medium">{{ currency((row as
              any).cost) }}</span>
            <span v-else class="text-slate-400">—</span>
          </template>
          <template #cell-status="{ row }">
            <UBadge :label="shippingStatusMeta((row as any).status).label"
              :color="shippingStatusMeta((row as any).status).color" variant="subtle" size="sm" />
          </template>
          <template #cell-created_at="{ row }">
            <span class="text-sm text-slate-500">{{ date((row as any).created_at) }}</span>
          </template>
          <template #row-actions="{ row }">
            <div class="flex items-center gap-0.5">
              <UButton v-if="(row as any).status !== 'cancelado' && (row as any).status !== 'entregado'"
                icon="i-lucide-arrow-right-left" color="neutral" variant="ghost" size="xs" aria-label="Cambiar estado"
                @click="openStatus(row as any)" />
              <UButton v-if="(row as any).tracking_number" icon="i-lucide-download" color="neutral" variant="ghost"
                size="xs" aria-label="Descargar etiqueta" @click="downloadLabel(row as any)" />
              <UButton v-if="(row as any).status !== 'cancelado' && (row as any).status !== 'entregado'"
                icon="i-lucide-x" color="error" variant="ghost" size="xs" aria-label="Cancelar envío"
                @click="openCancel((row as any).id)" />
            </div>
          </template>
        </DashboardDataTable>

        <UiPaginationBar :current-page="currentPage" :last-page="adminPagination?.last_page ?? 1"
          :total="adminPagination?.total" @update:current-page="loadPage" />
      </template>
      <template #proveedores>
        <div class="space-y-6 mt-6">
          <p class="text-sm text-theme-muted">
            Configura los proveedores de pago. Selecciona cuál está activo y guarda sus credenciales de forma segura.
          </p>

          <!-- Provider cards -->
          <div v-for="(fields, providerKey) in providerCredentialFields" :key="providerKey"
            class="surface rounded-2xl border overflow-hidden transition-all duration-200"
            :class="defaultProvider === providerKey ? 'border-theme-brand shadow-sm' : 'border-theme'">
            <!-- Header -->
            <div class="p-5 flex items-center gap-4">
              <!-- Icon -->
              <div class="w-12 h-12 rounded-xl flex items-center justify-center shrink-0 transition-colors"
                :class="defaultProvider === providerKey ? 'bg-theme-brand text-white' : 'bg-theme-imagenes text-theme-brand'">
                <UIcon :name="providerIcons[providerKey] || 'i-lucide-credit-card'" class="size-6" />
              </div>

              <!-- Info -->
              <div class="flex-1 min-w-0">
                <div class="flex items-center gap-2">
                  <p class="font-semibold text-theme">{{ providerLabels[providerKey] || providerKey }}</p>
                  <UBadge v-if="defaultProvider === providerKey" label="Activo" color="success" variant="subtle"
                    size="sm" />
                  <UBadge v-else-if="config?.providers[providerKey]?.configured" label="Configurado" color="neutral"
                    variant="subtle" size="sm" />
                  <UBadge v-else label="Sin configurar" color="warning" variant="subtle" size="sm" />
                </div>
                <p class="text-xs text-theme-muted mt-0.5">{{ providerDescriptions[providerKey] }}</p>
              </div>

              <!-- Actions -->
              <div class="flex items-center gap-2 shrink-0">
                <UButton v-if="config?.providers[providerKey]?.configured" label="Probar" icon="i-lucide-zap"
                  variant="outline" size="sm" :loading="testingProvider === providerKey"
                  @click="testConnection(String(providerKey))" />
                <UButton label="Activar" icon="i-lucide-check"
                  :color="defaultProvider === providerKey ? 'success' : 'neutral'"
                  :variant="defaultProvider === providerKey ? 'solid' : 'outline'" size="sm"
                  :disabled="defaultProvider === providerKey"
                  @click="defaultProvider = String(providerKey); saveDefaultProvider()" />
              </div>
            </div>

            <!-- Credentials form (collapsible) -->
            <div class="border-t border-theme bg-theme-alt/50">
              <UButton label="Credenciales API" icon="i-lucide-key" variant="ghost" size="sm"
                class="w-full justify-start px-5 py-3 rounded-none"
                @click="expandedCredentials[providerKey] = !expandedCredentials[providerKey]" />
              <div :class="[expandedCredentials[providerKey] ? '' : 'hidden', 'px-5 pb-5 space-y-4']">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                  <div v-for="field in fields" :key="field.key" class="space-y-1.5">
                    <label class="text-xs font-medium text-theme-muted">{{ field.label }}</label>
                    <UInput v-if="field.type !== 'select'"
                      :model-value="providerCredentials[providerKey]?.[field.key] || ''"
                      :type="field.key.includes('secret') || field.key.includes('token') || field.key.includes('private') || field.key.includes('key') || field.key.includes('password') ? 'password' : 'text'"
                      :placeholder="`Ingresa ${field.label.toLowerCase()}`" class="w-full"
                      @update:model-value="updateCredential(String(providerKey), field.key, String($event))" 
                      autocomplete="off"/>
                    <USelect v-else :model-value="providerCredentials[providerKey]?.[field.key] || 'sandbox'"
                      :items="(field.options ?? []).map((o: string) => ({ label: o, value: o }))" class="w-full"
                      @update:model-value="updateCredential(String(providerKey), field.key, String($event))" />
                  </div>
                </div>

                <div class="flex items-center justify-between">
                  <p class="text-xs text-theme-muted flex items-center gap-1.5">
                    <UIcon name="i-lucide-shield-check" class="size-3" />
                    Las credenciales se almacenan de forma encriptada.
                  </p>
                  <UButton label="Guardar credenciales" color="primary" size="sm"
                    :loading="savingProvider === providerKey" @click="saveProviderCredentials(String(providerKey))" />
                </div>
              </div>
            </div>
          </div>
        </div>
      </template>
    </UTabs>

    <UModal v-model:open="showStatus" :ui="{ content: 'glass-panel rounded-lg overflow-hidden' }">
      <template #header>
        <h3 class="font-semibold">
          Cambiar estado del envío
        </h3>
      </template>
      <template #body>
        <div class="p-4 space-y-4">
          <UiBaseSelect v-model="newStatus" label="Nuevo estado" :items="statusOptions" />
          <UiBaseButton block color="primary" label="Aplicar" @click="submitStatus" />
        </div>
      </template>
    </UModal>

    <UModal v-model:open="showCancel" :ui="{ content: 'glass-panel rounded-lg overflow-hidden' }">
      <template #header>
        <h3 class="font-semibold">
          Cancelar envío
        </h3>
      </template>
      <template #body>
        <div class="p-4 space-y-4">
          <p class="text-sm text-slate-500">
            El envío se marcará como cancelado y el pedido volverá a estado preparando.
          </p>
          <UiBaseButton block color="error" label="Confirmar cancelación" @click="submitCancel" />
        </div>
      </template>
    </UModal>
  </div>
</template>
