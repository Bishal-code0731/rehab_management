<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 class="page-title">Patient records</h1>
        <p class="page-sub">{{ meta.total ?? '…' }} {{ viewLabel }}patient{{ meta.total === 1 ? '' : 's' }}</p>
      </div>
      <div class="flex flex-wrap gap-2">
        <router-link to="/patients/returning"><Button label="Returning patient" icon="pi pi-replay" severity="secondary" outlined /></router-link>
        <router-link v-if="auth.can('patients.manage')" to="/patients/new"><Button label="Register patient" icon="pi pi-user-plus" /></router-link>
      </div>
    </div>

    <div class="card">
      <div class="px-4 pt-3 flex flex-wrap gap-1 border-b border-slate-100" role="tablist" aria-label="Patient view">
        <button v-for="t in views" :key="t.v" type="button" role="tab" :aria-selected="view === t.v"
          :class="['px-4 py-2.5 -mb-px text-sm font-medium border-b-2 transition', view === t.v ? 'border-teal-600 text-teal-700' : 'border-transparent text-slate-500 hover:text-slate-700']"
          @click="setView(t.v)">{{ t.l }}</button>
      </div>

      <div class="p-4 grid gap-3 md:grid-cols-2 xl:grid-cols-[1fr_170px_170px_200px_auto] items-center border-b border-slate-100">
        <IconField>
          <InputIcon class="pi pi-search" />
          <InputText v-model="filters.q" placeholder="Search name, code, phone, email or responsible person" aria-label="Search patients" @input="debounced" />
        </IconField>
        <Select v-model="filters.program" :options="programOptions" optionLabel="l" optionValue="v" placeholder="Any programme" showClear aria-label="Programme" @change="load(1)" />
        <Select v-model="filters.category" :options="categoryOptions" optionLabel="l" optionValue="v" placeholder="Any category" showClear aria-label="Category" @change="load(1)" />
        <Select v-model="filters.referral" :options="options.referral_sources || []" placeholder="Any referral" showClear filter aria-label="Referral by" @change="load(1)" />
        <Button label="Reset" icon="pi pi-filter-slash" severity="secondary" text :disabled="!hasFilters" @click="reset" />
      </div>

      <DataTable :value="rows" :loading="loading" lazy paginator :first="((meta.current_page || 1) - 1) * (meta.per_page || 15)" :rows="meta.per_page || 15"
        :totalRecords="meta.total || 0" @page="(e) => load(e.page + 1)" rowHover scrollable dataKey="id">
        <template #empty>
          <EmptyState icon="pi-users" title="No patients found" :text="hasFilters ? 'Try a different search or clear the filters.' : 'Registered patients will appear here.'">
            <router-link v-if="!hasFilters && auth.can('patients.manage')" to="/patients/new"><Button label="Register patient" icon="pi pi-user-plus" size="small" /></router-link>
          </EmptyState>
        </template>
        <Column header="Photo / ID" style="min-width: 130px">
          <template #body="{ data }">
            <div class="flex items-center gap-2.5">
              <img v-if="data.photo_url" :src="data.photo_url" :alt="`Photo of ${data.full_name}`" class="w-10 h-12 rounded-lg object-cover border border-slate-200" loading="lazy" />
              <div v-else class="w-10 h-12 rounded-lg bg-teal-50 text-teal-700 grid place-items-center text-xs font-semibold" aria-hidden="true">{{ initials(data.full_name) }}</div>
              <code class="text-xs text-slate-600">{{ data.patient_code }}</code>
            </div>
          </template>
        </Column>
        <Column header="Patient name" style="min-width: 170px">
          <template #body="{ data }">
            <router-link :to="`/patients/${data.id}`" class="font-medium text-slate-800 hover:text-teal-700">{{ data.full_name }}</router-link>
            <div class="text-xs text-slate-500">{{ data.phone }}<span v-if="data.age != null"> · {{ data.age }} yrs, {{ label(data.gender) }}</span></div>
          </template>
        </Column>
        <Column header="Program" style="min-width: 130px">
          <template #body="{ data }">
            <span class="text-sm">{{ programLabel(data.admission) }}</span>
            <div v-if="data.admission" class="text-xs text-slate-500">Treatment #{{ data.admission.treatment_number }}</div>
          </template>
        </Column>
        <Column header="Status track" style="min-width: 130px">
          <template #body="{ data }">
            <div class="flex flex-col items-start gap-1">
              <Tag :value="label(data.status)" :severity="data.status === 'in_treatment' ? 'success' : 'secondary'" />
              <Tag v-if="data.admission?.category" :value="categoryLabel(data.admission.category)" severity="info" />
            </div>
          </template>
        </Column>
        <Column header="Referral by" style="min-width: 120px"><template #body="{ data }"><span class="text-sm">{{ data.referred_by || '—' }}</span></template></Column>
        <Column header="Responsible person" style="min-width: 170px">
          <template #body="{ data }">
            <div class="text-sm">{{ data.responsible_name || '—' }}</div>
            <div class="text-xs text-slate-500">{{ data.responsible_relationship }}<span v-if="data.responsible_phone"> · {{ data.responsible_phone }}</span></div>
          </template>
        </Column>
        <Column header="Registration date" style="min-width: 150px">
          <template #body="{ data }">
            <div class="text-sm">{{ adToBs(localDay(data.created_at)) || '—' }} BS</div>
            <div class="text-xs text-slate-500">{{ date(localDay(data.created_at)) }}</div>
          </template>
        </Column>
        <Column header="Admission duration" style="min-width: 200px">
          <template #body="{ data }">
            <template v-if="data.admission">
              <div class="text-sm font-medium">{{ data.admission.days ?? 0 }} day{{ data.admission.days === 1 ? '' : 's' }}</div>
              <div class="text-xs text-slate-500">{{ date(data.admission.admission_date) }} → <template v-if="data.admission.discharge_date">{{ date(data.admission.discharge_date) }} (discharged)</template><template v-else>{{ date(data.admission.expected_discharge_date) }} (expected)</template></div>
            </template>
            <span v-else class="text-slate-400">—</span>
          </template>
        </Column>
        <Column header="Files" style="min-width: 70px"><template #body="{ data }"><span class="chip bg-slate-100 text-slate-700" :aria-label="`${data.files_count || 0} files`"><i class="pi pi-paperclip text-[10px]" /> {{ data.files_count || 0 }}</span></template></Column>
        <Column header="Actions" style="min-width: 130px">
          <template #body="{ data }">
            <div class="flex gap-1">
              <router-link :to="`/patients/${data.id}`"><Button icon="pi pi-eye" text rounded size="small" :aria-label="`View ${data.full_name}`" v-tooltip.top="'View'" /></router-link>
              <router-link v-if="auth.can('patients.manage')" :to="`/patients/${data.id}/edit`"><Button icon="pi pi-pencil" text rounded size="small" severity="secondary" :aria-label="`Edit ${data.full_name}`" v-tooltip.top="'Edit'" /></router-link>
              <Button v-if="auth.can('patients.delete')" icon="pi pi-trash" text rounded size="small" severity="danger" :aria-label="`Delete ${data.full_name}`" v-tooltip.top="'Delete'" @click="remove(data)" />
            </div>
          </template>
        </Column>
      </DataTable>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Button from 'primevue/button'
import DataTable from 'primevue/datatable'
import Column from 'primevue/column'
import Tag from 'primevue/tag'
import InputText from 'primevue/inputtext'
import Select from 'primevue/select'
import IconField from 'primevue/iconfield'
import InputIcon from 'primevue/inputicon'
import { useToast } from 'primevue/usetoast'
import { useConfirm } from 'primevue/useconfirm'
import EmptyState from '@/components/EmptyState.vue'
import { usePageMemory } from '@/utils/nav'
import http from '@/api/http'
import { useAuth } from '@/stores/auth'
import { adToBs, date, label, initials } from '@/utils/format'

const auth = useAuth(); const route = useRoute(); const router = useRouter(); const toast = useToast(); const confirm = useConfirm()
const views = [{ l: 'All patients', v: 'all' }, { l: 'Active', v: 'active' }, { l: 'Discharged', v: 'discharged' }]
const validView = (v) => (views.some((t) => t.v === v) ? v : 'all')
const view = ref(validView(route.query.view))
const filters = reactive({ q: route.query.q || '', program: route.query.program || null, category: route.query.category || null, referral: route.query.referral || null })
const rows = ref([]); const meta = ref({}); const loading = ref(false)
const options = ref({})

const programOptions = computed(() => Object.entries(options.value.programs || { four_months: 'Four Month', six_months: 'Six Month', one_year: 'One Year', custom: 'Custom' }).map(([v, l]) => ({ v, l })))
const categoryOptions = computed(() => Object.entries(options.value.categories || { in_house: 'In-house', out_house: 'Out-house', volunteer_staff: 'Volunteer staff' }).map(([v, l]) => ({ v, l })))
const viewLabel = computed(() => (view.value === 'all' ? '' : view.value + ' '))
const hasFilters = computed(() => !!(filters.q || filters.program || filters.category || filters.referral))
const programLabel = (a) => (!a ? '—' : a.program === 'custom' ? `Custom (${a.custom_days || '?'} days)` : (options.value.programs || {})[a.program] || label(a.program))
const categoryLabel = (c) => (options.value.categories || {})[c] || label(c)
// created_at is an ISO timestamp; show the local calendar day.
const localDay = (iso) => { if (!iso) return ''; const d = new Date(iso); return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10) }

const saved = usePageMemory('patients', () => ({ ...filters, page: meta.value?.current_page }), ({ page, ...f }) => Object.assign(filters, f))
let seq = 0 // only the newest answer is shown when searches overlap
async function load(page = 1) {
  loading.value = true; const my = ++seq
  try {
    const r = await http.get('/patients', { params: { page, view: view.value, q: filters.q || undefined, program: filters.program || undefined, category: filters.category || undefined, referral: filters.referral || undefined } }); if (my !== seq) return
    rows.value = r.data; meta.value = r.meta || {}
  } catch (e) {
    toast.add({ severity: 'error', summary: 'Could not load patients', detail: e.message, life: 5000 })
  } finally { if (my === seq) loading.value = false }
}
// The view tab lives in the URL (dashboard links use /patients?view=active).
function setView(v) {
  if (v === view.value) return
  const query = { view: v }
  Object.entries(filters).forEach(([k, val]) => { if (val) query[k] = val })
  router.replace({ query })
}
watch(() => route.query.view, (v) => { if (route.name === 'patients' && validView(v) !== view.value) { view.value = validView(v); load(1) } })
function reset() { Object.assign(filters, { q: '', program: null, category: null, referral: null }); load(1) }
let t; function debounced() { clearTimeout(t); t = setTimeout(() => load(1), 350) }

function remove(p) {
  confirm.require({
    header: 'Permanently delete patient?',
    message: `${p.full_name} (${p.patient_code}), their treatment history and all attached files will be permanently deleted. Patients with account ledger entries cannot be deleted.`,
    icon: 'pi pi-exclamation-triangle',
    acceptProps: { label: 'Delete permanently', severity: 'danger' }, rejectProps: { label: 'Cancel', severity: 'secondary', text: true },
    accept: async () => {
      try { const r = await http.delete(`/patients/${p.id}`); toast.add({ severity: 'success', summary: 'Deleted', detail: r.message, life: 4000 }); load(rows.value.length === 1 && meta.value.current_page > 1 ? meta.value.current_page - 1 : meta.value.current_page || 1) }
      catch (e) { toast.add({ severity: 'error', summary: 'Not deleted', detail: Object.values(e.errors || {})[0]?.[0] || e.message, life: 7000 }) }
    },
  })
}

onMounted(() => {
  http.get('/patients/options').then((r) => (options.value = r.data)).catch(() => {})
  load(saved.page || 1)
})
</script>
