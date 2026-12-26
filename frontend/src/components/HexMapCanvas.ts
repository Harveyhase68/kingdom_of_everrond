import { HexTile } from '../types/game';

const TERRAIN_COLORS: Record<string, string> = {
  sea: '#35607c',
  plains: '#9bb36b',
  forest: '#4f7a46',
  hills: '#a69668',
  mountain: '#7c7872',
  border_mountain: '#433f3b',
};

/**
 * Interactive mouse-draggable (pan) and wheel-zoomable HTML5 Canvas Hex World Map.
 * Renders terrain, rivers, coastal hints, cities, and outposts (strictly preserving stealth of enemy resource buildings).
 */
export class HexMapCanvas {
  private readonly canvas: HTMLCanvasElement;
  private readonly ctx: CanvasRenderingContext2D;
  private tiles: HexTile[] = [];
  private selected: HexTile | null = null;

  private offsetX = 0;
  private offsetY = 0;
  private zoom = 1.0;
  private hexRadius = 22;

  private dragging = false;
  private lastX = 0;
  private lastY = 0;
  private movedDistance = 0;

  constructor(
    container: HTMLElement,
    private readonly onSelectTile: (tile: HexTile) => void,
    private readonly onViewportPan: (centerQ: number, centerR: number) => void,
  ) {
    this.canvas = document.createElement('canvas');
    this.canvas.className = 'hex-map-canvas';
    this.canvas.width = Math.max(640, container.clientWidth || 800);
    this.canvas.height = 460;
    container.appendChild(this.canvas);

    const ctx = this.canvas.getContext('2d');
    if (!ctx) {
      throw new Error('2D Canvas context unavailable');
    }
    this.ctx = ctx;
    this.bindEvents();
  }

  public setTiles(tiles: HexTile[], centerQ?: number, centerR?: number): void {
    this.tiles = tiles;
    if (centerQ !== undefined && centerR !== undefined) {
      const { x, y } = this.axialToPixel(centerQ, centerR, this.hexRadius * this.zoom);
      this.offsetX = this.canvas.width / 2 - x;
      this.offsetY = this.canvas.height / 2 - y;
    }
    this.render();
  }

  public adjustZoom(delta: number): void {
    this.zoom = Math.max(0.55, Math.min(2.4, this.zoom + delta));
    this.render();
  }

  public render(): void {
    const ctx = this.ctx;
    ctx.clearRect(0, 0, this.canvas.width, this.canvas.height);
    ctx.fillStyle = '#243c4d';
    ctx.fillRect(0, 0, this.canvas.width, this.canvas.height);

    const r = this.hexRadius * this.zoom;

    for (const tile of this.tiles) {
      const { x, y } = this.axialToPixel(tile.q, tile.r, r);
      const px = x + this.offsetX;
      const py = y + this.offsetY;

      if (px < -r * 2 || px > this.canvas.width + r * 2 || py < -r * 2 || py > this.canvas.height + r * 2) {
        continue;
      }

      this.drawHex(px, py, r, TERRAIN_COLORS[tile.terrain] || '#8b8378', tile);
    }
  }

  private drawHex(cx: number, cy: number, radius: number, fill: string, tile: HexTile): void {
    const ctx = this.ctx;
    ctx.beginPath();
    for (let i = 0; i < 6; i++) {
      const angle = (Math.PI / 180) * (60 * i - 30);
      const vx = cx + radius * Math.cos(angle);
      const vy = cy + radius * Math.sin(angle);
      if (i === 0) {
        ctx.moveTo(vx, vy);
      } else {
        ctx.lineTo(vx, vy);
      }
    }
    ctx.closePath();

    ctx.fillStyle = fill;
    ctx.fill();

    // River ribbon overlay
    if (tile.has_river) {
      ctx.strokeStyle = '#5da9d6';
      ctx.lineWidth = Math.max(2, radius * 0.16);
      ctx.beginPath();
      ctx.moveTo(cx, cy - radius * 0.72);
      ctx.lineTo(cx, cy + radius * 0.72);
      ctx.stroke();
    }

    // Territory border coloring
    if (tile.owner_user_id !== null) {
      ctx.strokeStyle = tile.is_own ? '#f4d35e' : '#c94a38';
      ctx.lineWidth = tile.is_own ? 2.4 : 2.0;
    } else {
      ctx.strokeStyle = 'rgba(32, 24, 16, 0.28)';
      ctx.lineWidth = 1;
    }
    ctx.stroke();

    // Selected tile highlight
    if (this.selected && this.selected.id === tile.id) {
      ctx.strokeStyle = '#ffffff';
      ctx.lineWidth = 3;
      ctx.stroke();
    }

    // City & Outpost icons (only visible structures — mines/fields stay hidden)
    if (tile.tile_role === 'city') {
      ctx.fillStyle = tile.is_own ? '#f4d35e' : '#f2ded8';
      ctx.strokeStyle = '#241b12';
      ctx.lineWidth = 1.5;
      ctx.fillRect(cx - radius * 0.35, cy - radius * 0.3, radius * 0.7, radius * 0.6);
      ctx.strokeRect(cx - radius * 0.35, cy - radius * 0.3, radius * 0.7, radius * 0.6);
    } else if (tile.tile_role === 'outpost') {
      ctx.fillStyle = tile.is_own ? '#f4d35e' : '#e07a5f';
      ctx.beginPath();
      ctx.arc(cx, cy, radius * 0.26, 0, Math.PI * 2);
      ctx.fill();
    }
  }

  private axialToPixel(q: number, r: number, size: number): { x: number; y: number } {
    const x = size * Math.sqrt(3) * (q + r / 2);
    const y = size * (3 / 2) * r;
    return { x, y };
  }

  private bindEvents(): void {
    this.canvas.addEventListener('mousedown', (e) => {
      this.dragging = true;
      this.lastX = e.clientX;
      this.lastY = e.clientY;
      this.movedDistance = 0;
    });

    window.addEventListener('mousemove', (e) => {
      if (!this.dragging) {
        return;
      }
      const dx = e.clientX - this.lastX;
      const dy = e.clientY - this.lastY;
      this.lastX = e.clientX;
      this.lastY = e.clientY;
      this.offsetX += dx;
      this.offsetY += dy;
      this.movedDistance += Math.hypot(dx, dy);
      this.render();
    });

    window.addEventListener('mouseup', () => {
      if (!this.dragging) {
        return;
      }
      this.dragging = false;
      if (this.movedDistance > 60) {
        const center = this.pickCenterCoord();
        if (center) {
          this.onViewportPan(center.q, center.r);
        }
      }
    });

    this.canvas.addEventListener('wheel', (e) => {
      e.preventDefault();
      this.adjustZoom(e.deltaY < 0 ? 0.14 : -0.14);
    }, { passive: false });

    this.canvas.addEventListener('click', (e) => {
      if (this.movedDistance > 8) {
        return;
      }
      const rect = this.canvas.getBoundingClientRect();
      const clickX = e.clientX - rect.left;
      const clickY = e.clientY - rect.top;
      const r = this.hexRadius * this.zoom;

      let closest: HexTile | null = null;
      let bestDist = r * 1.1;

      for (const tile of this.tiles) {
        const { x, y } = this.axialToPixel(tile.q, tile.r, r);
        const dist = Math.hypot(clickX - (x + this.offsetX), clickY - (y + this.offsetY));
        if (dist < bestDist) {
          bestDist = dist;
          closest = tile;
        }
      }

      if (closest) {
        this.selected = closest;
        this.render();
        this.onSelectTile(closest);
      }
    });
  }

  private pickCenterCoord(): { q: number; r: number } | null {
    const r = this.hexRadius * this.zoom;
    const cx = this.canvas.width / 2;
    const cy = this.canvas.height / 2;
    let best: HexTile | null = null;
    let bestDist = Infinity;

    for (const tile of this.tiles) {
      const { x, y } = this.axialToPixel(tile.q, tile.r, r);
      const d = Math.hypot(cx - (x + this.offsetX), cy - (y + this.offsetY));
      if (d < bestDist) {
        bestDist = d;
        best = tile;
      }
    }
    return best ? { q: best.q, r: best.r } : null;
  }
}
