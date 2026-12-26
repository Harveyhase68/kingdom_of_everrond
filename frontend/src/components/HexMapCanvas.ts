import { HexTile, RulerPosition } from '../types/game';

const TERRAIN_COLORS: Record<string, string> = {
  sea: '#35607c',
  plains: '#9bb36b',
  forest: '#4f7a46',
  hills: '#a69668',
  mountain: '#7c7872',
  border_mountain: '#433f3b',
};

export interface TooltipFormatter {
  formatOwnerTooltip(tile: HexTile): string;
  rulerLabel(): string;
}

/**
 * Interactive mouse-draggable (pan) and focal-point-zoomable HTML5 Canvas Hex World Map.
 *
 * - Uses odd-r horizontal offset coordinates (perfectly horizontal rows).
 * - Dynamically resizes to fill available viewport height & width cleanly.
 * - Renders the player's Ruler marker (royal crown + travel path when moving) on top of the map.
 * - Renders floating player hover tooltips directly above Cities and Outposts.
 */
export class HexMapCanvas {
  private readonly stage: HTMLDivElement;
  private readonly canvas: HTMLCanvasElement;
  private readonly tooltip: HTMLDivElement;
  private readonly ctx: CanvasRenderingContext2D;
  private tiles: HexTile[] = [];
  private rulerPos: RulerPosition | null = null;
  private selected: HexTile | null = null;
  private hovered: HexTile | null = null;

  private offsetX = 0;
  private offsetY = 0;
  private zoom = 1.0;
  private readonly hexRadius = 24;

  private dragging = false;
  private lastX = 0;
  private lastY = 0;
  private movedDistance = 0;

  private readonly onMouseMoveBound: (e: MouseEvent) => void;
  private readonly onMouseUpBound: () => void;
  private readonly onResizeBound: () => void;

  constructor(
    container: HTMLElement,
    private readonly onSelectTile: (tile: HexTile) => void,
    private readonly onViewportPan: (centerQ: number, centerR: number) => void,
    private readonly tooltipFormatter: TooltipFormatter,
  ) {
    this.stage = document.createElement('div');
    this.stage.className = 'map-stage';

    this.canvas = document.createElement('canvas');
    this.canvas.className = 'hex-map-canvas';

    this.tooltip = document.createElement('div');
    this.tooltip.className = 'map-tooltip';
    this.tooltip.style.display = 'none';

    this.stage.appendChild(this.canvas);
    this.stage.appendChild(this.tooltip);
    container.appendChild(this.stage);

    const ctx = this.canvas.getContext('2d');
    if (!ctx) {
      throw new Error('2D Canvas context unavailable');
    }
    this.ctx = ctx;

    this.syncCanvasDimensions();

    this.onMouseMoveBound = (e: MouseEvent) => this.handleWindowMouseMove(e);
    this.onMouseUpBound = () => this.handleWindowMouseUp();
    this.onResizeBound = () => {
      const prevCenter = this.pickCenterCoord();
      this.syncCanvasDimensions();
      if (prevCenter) {
        this.centerOn(prevCenter.q, prevCenter.r);
      } else {
        this.render();
      }
    };
    this.bindEvents();
  }

  public destroy(): void {
    window.removeEventListener('mousemove', this.onMouseMoveBound);
    window.removeEventListener('mouseup', this.onMouseUpBound);
    window.removeEventListener('resize', this.onResizeBound);
  }

  public setRulerPosition(pos: RulerPosition | null): void {
    this.rulerPos = pos;
    this.render();
  }

  public setTiles(tiles: HexTile[], centerQ?: number, centerR?: number): void {
    this.tiles = tiles;
    this.syncCanvasDimensions();
    if (centerQ !== undefined && centerR !== undefined) {
      this.centerOn(centerQ, centerR);
    } else {
      this.render();
    }
  }

  public centerOn(q: number, r: number): void {
    const { x, y } = this.oddRToPixel(q, r, this.hexRadius * this.zoom);
    this.offsetX = this.canvas.width / 2 - x;
    this.offsetY = this.canvas.height / 2 - y;
    this.render();
  }

  public adjustZoom(delta: number, focusX?: number, focusY?: number): void {
    const oldZoom = this.zoom;
    const newZoom = Math.max(0.55, Math.min(2.6, oldZoom + delta));
    if (Math.abs(newZoom - oldZoom) < 0.0001) {
      return;
    }

    const fx = focusX ?? this.canvas.width / 2;
    const fy = focusY ?? this.canvas.height / 2;
    const scaleRatio = newZoom / oldZoom;

    this.offsetX = fx - (fx - this.offsetX) * scaleRatio;
    this.offsetY = fy - (fy - this.offsetY) * scaleRatio;
    this.zoom = newZoom;
    this.render();
  }

  public render(): void {
    const ctx = this.ctx;
    ctx.clearRect(0, 0, this.canvas.width, this.canvas.height);
    ctx.fillStyle = '#243c4d';
    ctx.fillRect(0, 0, this.canvas.width, this.canvas.height);

    const r = this.hexRadius * this.zoom;

    for (const tile of this.tiles) {
      const { x, y } = this.oddRToPixel(tile.q, tile.r, r);
      const px = x + this.offsetX;
      const py = y + this.offsetY;

      if (px < -r * 2 || px > this.canvas.width + r * 2 || py < -r * 2 || py > this.canvas.height + r * 2) {
        continue;
      }

      this.drawHex(px, py, r, TERRAIN_COLORS[tile.terrain] || '#8b8378', tile);
    }

    this.drawRulerOverlay(r);
  }

  private drawRulerOverlay(radius: number): void {
    if (!this.rulerPos) {
      return;
    }
    const ctx = this.ctx;
    const start = this.oddRToPixel(this.rulerPos.q, this.rulerPos.r, radius);
    let rx = start.x + this.offsetX;
    let ry = start.y + this.offsetY;

    // If traveling toward a target hex, draw a dashed royal route and position ruler along the path
    if (this.rulerPos.is_moving && this.rulerPos.target_q !== null && this.rulerPos.target_r !== null) {
      const dest = this.oddRToPixel(this.rulerPos.target_q, this.rulerPos.target_r, radius);
      const dx = dest.x + this.offsetX;
      const dy = dest.y + this.offsetY;

      ctx.save();
      ctx.strokeStyle = '#ffdf70';
      ctx.lineWidth = 2.6;
      ctx.setLineDash([6, 4]);
      ctx.beginPath();
      ctx.moveTo(rx, ry);
      ctx.lineTo(dx, dy);
      ctx.stroke();
      ctx.restore();

      // Place moving ruler visually halfway along the route so movement is unmistakable
      rx = (rx + dx) / 2;
      ry = (ry + dy) / 2;
    }

    // Glowing royal medallion + gold crown icon
    const badgeR = Math.max(9, radius * 0.46);
    ctx.save();
    ctx.beginPath();
    ctx.arc(rx, ry - radius * 0.15, badgeR, 0, Math.PI * 2);
    ctx.fillStyle = '#241a10';
    ctx.fill();
    ctx.lineWidth = 2.4;
    ctx.strokeStyle = '#f8d35c';
    ctx.stroke();

    // 3-point medieval crown glyph inside badge
    const cw = badgeR * 1.15;
    const ch = badgeR * 0.72;
    const cx = rx;
    const cy = ry - radius * 0.15;
    ctx.fillStyle = '#f8d35c';
    ctx.beginPath();
    ctx.moveTo(cx - cw * 0.5, cy + ch * 0.45);
    ctx.lineTo(cx - cw * 0.5, cy - ch * 0.25);
    ctx.lineTo(cx - cw * 0.2, cy + ch * 0.08);
    ctx.lineTo(cx, cy - ch * 0.5);
    ctx.lineTo(cx + cw * 0.2, cy + ch * 0.08);
    ctx.lineTo(cx + cw * 0.5, cy - ch * 0.25);
    ctx.lineTo(cx + cw * 0.5, cy + ch * 0.45);
    ctx.closePath();
    ctx.fill();

    // Label pill beneath the crown
    const label = this.tooltipFormatter.rulerLabel();
    ctx.font = 'bold 11px "Source Sans 3", sans-serif';
    const textW = ctx.measureText(label).width;
    const pillW = textW + 10;
    const pillH = 16;
    const pillX = cx - pillW / 2;
    const pillY = cy + badgeR + 3;

    ctx.fillStyle = 'rgba(36, 26, 16, 0.9)';
    ctx.fillRect(pillX, pillY, pillW, pillH);
    ctx.strokeStyle = '#f8d35c';
    ctx.lineWidth = 1;
    ctx.strokeRect(pillX, pillY, pillW, pillH);

    ctx.fillStyle = '#f8e6b4';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText(label, cx, pillY + pillH / 2);
    ctx.restore();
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

    if (tile.has_river) {
      ctx.strokeStyle = '#5da9d6';
      ctx.lineWidth = Math.max(2, radius * 0.16);
      ctx.beginPath();
      ctx.moveTo(cx, cy - radius * 0.72);
      ctx.lineTo(cx, cy + radius * 0.72);
      ctx.stroke();
    }

    if (tile.owner_user_id !== null) {
      ctx.strokeStyle = tile.is_own ? '#f4d35e' : '#c94a38';
      ctx.lineWidth = tile.is_own ? 2.5 : 2.0;
      ctx.setLineDash([]);
    } else if (tile.can_claim_adjacent) {
      ctx.strokeStyle = 'rgba(244, 211, 94, 0.85)';
      ctx.lineWidth = 1.6;
      ctx.setLineDash([4, 3]);
    } else {
      ctx.strokeStyle = 'rgba(32, 24, 16, 0.25)';
      ctx.lineWidth = 1;
      ctx.setLineDash([]);
    }
    ctx.stroke();
    ctx.setLineDash([]);

    if (this.hovered && this.hovered.id === tile.id) {
      ctx.strokeStyle = 'rgba(255, 255, 255, 0.65)';
      ctx.lineWidth = 2;
      ctx.stroke();
    }
    if (this.selected && this.selected.id === tile.id) {
      ctx.strokeStyle = '#ffffff';
      ctx.lineWidth = 3;
      ctx.stroke();
    }

    if (tile.tile_role === 'city') {
      ctx.fillStyle = tile.is_own ? '#f4d35e' : '#f2ded8';
      ctx.strokeStyle = '#241b12';
      ctx.lineWidth = 1.5;
      ctx.fillRect(cx - radius * 0.36, cy - radius * 0.30, radius * 0.72, radius * 0.60);
      ctx.strokeRect(cx - radius * 0.36, cy - radius * 0.30, radius * 0.72, radius * 0.60);
    } else if (tile.tile_role === 'outpost') {
      ctx.fillStyle = tile.is_own ? '#f4d35e' : '#e07a5f';
      ctx.strokeStyle = '#241b12';
      ctx.lineWidth = 1.2;
      ctx.beginPath();
      ctx.arc(cx, cy, radius * 0.28, 0, Math.PI * 2);
      ctx.fill();
      ctx.stroke();
    }
  }

  private syncCanvasDimensions(): void {
    const rect = this.canvas.getBoundingClientRect();
    const w = Math.max(640, Math.floor(rect.width || this.stage.clientWidth || window.innerWidth - 64));
    const h = Math.max(480, Math.floor(rect.height || window.innerHeight - 285));
    if (this.canvas.width !== w || this.canvas.height !== h) {
      this.canvas.width = w;
      this.canvas.height = h;
    }
  }

  private oddRToPixel(q: number, r: number, size: number): { x: number; y: number } {
    const x = size * Math.sqrt(3) * (q + (r & 1) * 0.5);
    const y = size * 1.5 * r;
    return { x, y };
  }

  private canvasCoordsFromEvent(e: MouseEvent): { x: number; y: number } {
    const rect = this.canvas.getBoundingClientRect();
    const scaleX = this.canvas.width / Math.max(1, rect.width);
    const scaleY = this.canvas.height / Math.max(1, rect.height);
    return {
      x: (e.clientX - rect.left) * scaleX,
      y: (e.clientY - rect.top) * scaleY,
    };
  }

  private findTileAtPixel(px: number, py: number): HexTile | null {
    const r = this.hexRadius * this.zoom;
    let closest: HexTile | null = null;
    let bestDist = r * 1.05;

    for (const tile of this.tiles) {
      const { x, y } = this.oddRToPixel(tile.q, tile.r, r);
      const dist = Math.hypot(px - (x + this.offsetX), py - (y + this.offsetY));
      if (dist < bestDist) {
        bestDist = dist;
        closest = tile;
      }
    }
    return closest;
  }

  private updateHoverTooltip(tile: HexTile | null): void {
    if (!tile || tile.owner_user_id === null || tile.tile_role === 'wild') {
      this.tooltip.style.display = 'none';
      return;
    }

    const r = this.hexRadius * this.zoom;
    const { x, y } = this.oddRToPixel(tile.q, tile.r, r);
    const rect = this.canvas.getBoundingClientRect();
    const cssScaleX = rect.width / Math.max(1, this.canvas.width);
    const cssScaleY = rect.height / Math.max(1, this.canvas.height);

    const screenX = (x + this.offsetX) * cssScaleX;
    const screenY = (y + this.offsetY - r * 1.15) * cssScaleY;

    this.tooltip.innerHTML = this.tooltipFormatter.formatOwnerTooltip(tile);
    this.tooltip.style.display = 'block';
    this.tooltip.style.left = `${Math.max(12, Math.min(rect.width - 230, screenX - 105))}px`;
    this.tooltip.style.top = `${Math.max(8, screenY - this.tooltip.offsetHeight - 8)}px`;
  }

  private bindEvents(): void {
    this.canvas.addEventListener('mousedown', (e) => {
      this.dragging = true;
      this.lastX = e.clientX;
      this.lastY = e.clientY;
      this.movedDistance = 0;
      this.tooltip.style.display = 'none';
    });

    window.addEventListener('mousemove', this.onMouseMoveBound);
    window.addEventListener('mouseup', this.onMouseUpBound);
    window.addEventListener('resize', this.onResizeBound);

    this.canvas.addEventListener('mousemove', (e) => {
      if (this.dragging) {
        return;
      }
      const pt = this.canvasCoordsFromEvent(e);
      const hit = this.findTileAtPixel(pt.x, pt.y);
      if (hit?.id !== this.hovered?.id) {
        this.hovered = hit;
        this.render();
      }
      this.updateHoverTooltip(hit);
    });

    this.canvas.addEventListener('mouseleave', () => {
      this.hovered = null;
      this.tooltip.style.display = 'none';
      this.render();
    });

    this.canvas.addEventListener('wheel', (e) => {
      e.preventDefault();
      const pt = this.canvasCoordsFromEvent(e);
      const step = e.deltaY < 0 ? 0.16 : -0.16;
      this.adjustZoom(step, pt.x, pt.y);
      this.updateHoverTooltip(this.hovered);
    }, { passive: false });

    this.canvas.addEventListener('click', (e) => {
      if (this.movedDistance > 8) {
        return;
      }
      const pt = this.canvasCoordsFromEvent(e);
      const closest = this.findTileAtPixel(pt.x, pt.y);
      if (closest) {
        this.selected = closest;
        this.render();
        this.onSelectTile(closest);
      }
    });
  }

  private handleWindowMouseMove(e: MouseEvent): void {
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
  }

  private handleWindowMouseUp(): void {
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
  }

  private pickCenterCoord(): { q: number; r: number } | null {
    const r = this.hexRadius * this.zoom;
    const cx = this.canvas.width / 2;
    const cy = this.canvas.height / 2;
    let best: HexTile | null = null;
    let bestDist = Infinity;

    for (const tile of this.tiles) {
      const { x, y } = this.oddRToPixel(tile.q, tile.r, r);
      const d = Math.hypot(cx - (x + this.offsetX), cy - (y + this.offsetY));
      if (d < bestDist) {
        bestDist = d;
        best = tile;
      }
    }
    return best ? { q: best.q, r: best.r } : null;
  }
}
