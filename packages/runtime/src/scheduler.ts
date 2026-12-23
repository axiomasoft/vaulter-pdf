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

export class RenderScheduler {
  private queue: RenderTask[] = []
  private active: { task: RenderTask; controller: AbortController } | null = null
  private generation = 0
  private peakPixels = 0

  enqueue(task: Omit<RenderTask, 'generation'>): void {
    const pixels = task.width * task.height
    if (pixels > MAX_CANVAS_PIXELS) {
      throw new Error(`Canvas pixel limit exceeded: ${pixels} > ${MAX_CANVAS_PIXELS}`)
    }
    if (pixels > this.peakPixels) {
      this.peakPixels = pixels
    }
    this.queue.push({ ...task, generation: this.generation })
    this.queue.sort((a, b) => PRIORITY_ORDER[a.priority] - PRIORITY_ORDER[b.priority])
    this.pump()
  }

  pendingCount(): number {
    return this.queue.length + (this.active ? 1 : 0)
  }

  peakCanvasPixels(): number {
    return this.peakPixels
  }

  cancelAll(): void {
    this.generation += 1
    this.queue = []
    if (this.active) {
      this.active.controller.abort()
      this.active = null
    }
  }

  private pump(): void {
    if (this.active || this.queue.length === 0) return
    const next = this.queue.shift()!
    const controller = new AbortController()
    this.active = { task: next, controller }
    void next.run(controller.signal).finally(() => {
      if (this.active?.task === next) {
        this.active = null
        this.pump()
      }
    })
  }
}
