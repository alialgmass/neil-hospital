import { computed, ref, watch } from 'vue'
import type { Ref } from 'vue'
import { availableLines } from '@/actions/Modules/Inventory/Controllers/StoreController'
import type { StockLine } from './types'

/**
 * In-stock lines of the picked product (earliest expiry first), with
 * per-power availability for lenses.
 */
export function useProductLines(productId: Ref<string>) {
    const lines = ref<StockLine[]>([])
    const loading = ref(false)

    async function load(): Promise<void> {
        lines.value = []

        if (!productId.value) {
            return
        }

        loading.value = true

        try {
            const response = await fetch(availableLines(productId.value).url, { headers: { Accept: 'application/json' } })
            lines.value = response.ok ? await response.json() : []
        } finally {
            loading.value = false
        }
    }

    watch(productId, load)

    /** { "21.50": total available } across lots. */
    const powerAvailability = computed<Record<string, number>>(() => {
        const map: Record<string, number> = {}

        lines.value.forEach((l) => {
            if (l.power === null || l.power === undefined) {
                return
            }

            const key = Number(l.power).toFixed(2)
            map[key] = (map[key] ?? 0) + Number(l.quantity)
        })

        return map
    })

    return { lines, loading, load, powerAvailability }
}
