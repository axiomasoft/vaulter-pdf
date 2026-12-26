export type RenderPriority = 'visible' | 'adjacent' | 'thumbnail'

export const MAX_CANVAS_PIXELS = 16_000_000
export const MAX_TOTAL_ACTIVE_PIXELS = 48_000_000

const PRIORITY_ORDER: Record<RenderPriority, number> = {
  visible: 0,
  adjacent: 1,
  thumbnail: 2,
}

export interface RenderTask {
  id: string
  page: number
  priority: RenderPriority
  width: number
  height: number
  generation: number
  run: (signal: AbortSignal) => Promise<void>
}

export interface RenderSchedulerOptions {
  maxConcurrency?: number
  maxCanvasPixels?: number
  maxTotalActivePixels?: number
}

interface ActiveEntry {
  task: RenderTask
  pixels: number
  controller: AbortController
}

export class RenderScheduler {
  private queue: RenderTask[] = []
  private readonly active = new Map<string, ActiveEntry>()
  private generation = 0
  private activePixels = 0
  private peakPixels = 0
  private readonly maxConcurrency: number
  private readonly maxCanvasPixels: number
  private readonly maxTotalActivePixels: number

  constructor(options: RenderSchedulerOptions = {}) {
    const maxConcurrency = options.maxConcurrency ?? 2
    const maxCanvasPixels = options.maxCanvasPixels ?? MAX_CANVAS_PIXELS
    const maxTotalActivePixels = options.maxTotalActivePixels ?? MAX_TOTAL_ACTIVE_PIXELS

    if (!Number.isInteger(maxConcurrency) || maxConcurrency < 1) {
      throw new RangeError('maxConcurrency must be an integer >= 1')
    }
    if (!Number.isFinite(maxCanvasPixels) || maxCanvasPixels <= 0) {
      throw new RangeError('maxCanvasPixels must be a finite positive number')
    }
    if (!Number.isFinite(maxTotalActivePixels) || maxTotalActivePixels < maxCanvasPixels) {
      throw new RangeError('maxTotalActivePixels must be >= maxCanvasPixels')
    }

    this.maxConcurrency = maxConcurrency
    this.maxCanvasPixels = maxCanvasPixels
    this.maxTotalActivePixels = maxTotalActivePixels
  }

  enqueue(task: Omit<RenderTask, 'generation'>): void {
    if (!Number.isFinite(task.width) || !Number.isFinite(task.height) || task.width <= 0 || task.height <= 0) {
      throw new RangeError(`Canvas dimensions must be finite positive numbers (got ${task.width}x${task.height})`)
    }
    const pixels = task.width * task.height
    if (!Number.isFinite(pixels) || pixels > this.maxCanvasPixels) {
      throw new Error(`Canvas pixel limit exceeded: ${pixels} > ${this.maxCanvasPixels}`)
    }

    // Deduplicate queued task with same id (keep highest priority / newest spec)
    const existingIdx = this.queue.findIndex((queued) => queued.id === task.id)
    if (existingIdx !== -1) {
      this.queue.splice(existingIdx, 1)
    }

    this.queue.push({ ...task, generation: this.generation })
    this.queue.sort((a, b) => PRIORITY_ORDER[a.priority] - PRIORITY_ORDER[b.priority])
    this.pump()
  }

  pendingCount(): number {
    return this.queue.length + this.active.size
  }

  activeCount(): number {
    return this.active.size
  }

  activePixelCount(): number {
    return this.activePixels
  }

  peakCanvasPixels(): number {
    return this.peakPixels
  }

  cancelAll(): void {
    this.generation += 1
    this.queue = []
    for (const entry of this.active.values()) {
      entry.controller.abort()
    }
    this.active.clear()
    this.activePixels = 0
  }

  private pump(): void {
    while (this.queue.length > 0) {
      const next = this.queue[0]
      const nextPixels = next.width * next.height

      const needsConcurrencySlot = this.active.size >= this.maxConcurrency
      const needsPixelBudget = this.activePixels + nextPixels > this.maxTotalActivePixels

      if (needsConcurrencySlot || needsPixelBudget) {
        const evicted = this.evictLowerPriorityFor(next, nextPixels)
        if (!evicted) {
          break
        }
        continue
      }

      this.queue.shift()
      const controller = new AbortController()
      const entry: ActiveEntry = { task: next, pixels: nextPixels, controller }
      this.active.set(next.id, entry)
      this.activePixels += nextPixels
      if (this.activePixels > this.peakPixels) {
        this.peakPixels = this.activePixels
      }

      let execution: Promise<void>
      try {
        execution = Promise.resolve(next.run(controller.signal))
      } catch {
        execution = Promise.resolve()
      }

      void execution
        .catch(() => undefined)
        .finally(() => {
          const current = this.active.get(next.id)
          if (current === entry) {
            this.active.delete(next.id)
            this.activePixels = Math.max(0, this.activePixels - entry.pixels)
            this.pump()
          }
        })
    }
  }

  private evictLowerPriorityFor(candidate: RenderTask, candidatePixels: number): boolean {
    const candidateRank = PRIORITY_ORDER[candidate.priority]
    const victims = Array.from(this.active.values())
      .filter((entry) => PRIORITY_ORDER[entry.task.priority] > candidateRank)
      .sort((a, b) => PRIORITY_ORDER[b.task.priority] - PRIORITY_ORDER[a.task.priority])

    if (victims.length === 0) {
      return false
    }

    let evictedAny = false
    for (const victim of victims) {
      this.active.delete(victim.task.id)
      this.activePixels = Math.max(0, this.activePixels - victim.pixels)
      victim.controller.abort()
      evictedAny = true

      // Re-queue adjacent pages for later rendering; thumbnails can be rescheduled on demand
      if (victim.task.priority === 'adjacent' && victim.task.generation === this.generation) {
        this.queue.push(victim.task)
        this.queue.sort((a, b) => PRIORITY_ORDER[a.priority] - PRIORITY_ORDER[b.priority])
      }

      if (
        this.active.size < this.maxConcurrency &&
        this.activePixels + candidatePixels <= this.maxTotalActivePixels
      ) {
        break
      }
    }

    return evictedAny
  }
}
