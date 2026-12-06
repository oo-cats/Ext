'use strict';

const { createHash } = require('node:crypto');
const HEX = /^[a-f0-9]{32}$/;
const COLOR = /^#[a-f0-9]{6}$/;
const TOOLS = new Set(['pen', 'eraser', 'line', 'rect', 'ellipse']);

function check(condition, code = 'invalid_ink') {
  if (!condition) throw new Error(code);
}

function number(value, min, max, scale = 10) {
  check(Number.isFinite(value) && value >= min && value <= max);
  return Math.sign(value) * Math.round(Math.abs(value) * scale) / scale || 0;
}

function point(value, size) {
  check(Array.isArray(value) && value.length === 3);
  return [number(value[0], 0, size.width), number(value[1], 0, size.height), number(value[2], 0, 1, 1000)];
}

function digest(content) {
  const round = (v, scale) => Math.sign(v) * Math.round(Math.abs(v) * scale);
  const strokes = content.strokes.map(s => [s.id, s.tool, s.color, round(s.size, 10), s.pointerType,
    s.points.map(([x, y, p]) => [round(x, 10), round(y, 10), round(p, 1000)])]);
  const stickers = content.stickers.map(s => [s.id, s.attachmentId,
    ...['x', 'y', 'width', 'height', 'rotation'].map(key => round(s[key], 10))]);
  return createHash('sha256').update(JSON.stringify([strokes, stickers])).digest('hex');
}

function makeDraft(row) {
  return { ...row, content: row.content, active: null, pointCount: row.content.strokes.reduce((sum, s) => sum + s.points.length, 0),
    undo: new Map(), seq: row.savedOpSeq, accepted: new Map(), lastEvent: 0 };
}

function apply(draft, msg, size) {
  const { op, strokeId } = msg;
  const { content } = draft;
  switch (op) {
    case 'stroke.begin': {
      check(!draft.active && typeof strokeId === 'string' && HEX.test(strokeId) && !content.strokes.some(s => s.id === strokeId));
      check(TOOLS.has(msg.tool) && COLOR.test(msg.color) && ['pen', 'mouse', 'touch'].includes(msg.pointerType));
      check(content.strokes.length < 1500 && draft.pointCount < 30000, 'stroke_budget');
      const p = point(msg.point, size);
      const stroke = { id: strokeId, tool: msg.tool, color: msg.color, size: number(msg.size, 1, 32), pointerType: msg.pointerType, points: [p] };
      draft.active = { stroke, rawCount: 1 };
      return { op, strokeId, tool: stroke.tool, color: stroke.color, size: stroke.size, pointerType: stroke.pointerType, point: p };
    }
    case 'stroke.points': {
      const active = draft.active;
      check(active?.stroke.id === strokeId && active.rawCount === msg.from && Array.isArray(msg.points)
        && msg.points.length >= 1 && msg.points.length <= 128);
      const points = msg.points.map(p => point(p, size));
      if (['pen', 'eraser'].includes(active.stroke.tool)) {
        check(draft.pointCount + active.rawCount + points.length <= 30000, 'stroke_budget');
        active.stroke.points.push(...points);
      } else {
        active.stroke.points[1] = points.at(-1);
      }
      active.rawCount += points.length;
      return { op, strokeId, from: msg.from, points };
    }
    case 'stroke.end':
    case 'stroke.cancel': {
      const active = draft.active;
      check(active?.stroke.id === strokeId && active.rawCount === msg.count);
      if (op === 'stroke.end') {
        if (!['pen', 'eraser'].includes(active.stroke.tool) && active.stroke.points.length === 1) {
          active.stroke.points.push(active.stroke.points[0]);
        }
        check(draft.pointCount + active.stroke.points.length <= 30000, 'stroke_budget');
        draft.pointCount += active.stroke.points.length;
        content.strokes.push(active.stroke);
      }
      draft.active = null;
      return { op, strokeId, count: msg.count };
    }
    case 'stroke.remove': {
      check(!draft.active);
      const index = content.strokes.findIndex(s => s.id === strokeId);
      check(index !== -1);
      const [stroke] = content.strokes.splice(index, 1);
      draft.pointCount -= stroke.points.length;
      draft.undo.set(strokeId, { stroke, index });
      if (draft.undo.size > 64) draft.undo.delete(draft.undo.keys().next().value);
      return { op, strokeId };
    }
    case 'stroke.restore': {
      const removed = draft.undo.get(strokeId);
      check(!draft.active && removed && !content.strokes.some(s => s.id === strokeId));
      check(content.strokes.length < 1500 && draft.pointCount + removed.stroke.points.length <= 30000, 'stroke_budget');
      content.strokes.splice(removed.index, 0, removed.stroke);
      draft.pointCount += removed.stroke.points.length;
      draft.undo.delete(strokeId);
      return { op, strokeId, index: removed.index, stroke: removed.stroke };
    }
    case 'sticker.put': {
      const s = msg.sticker;
      check(!draft.active && s && typeof s.id === 'string' && HEX.test(s.id) && draft.media.includes(s.attachmentId), 'media_unavailable');
      const sticker = { id: s.id, attachmentId: s.attachmentId, x: number(s.x, 0, size.width),
        y: number(s.y, 0, size.height), width: number(s.width, 1, size.width * 2),
        height: number(s.height, 1, size.height * 2), rotation: number(s.rotation, -180, 180) };
      const index = content.stickers.findIndex(item => item.id === s.id);
      check(index >= 0 || content.stickers.length < 32);
      if (index >= 0) content.stickers.splice(index, 1);
      const at = Number.isInteger(msg.index)
        ? Math.min(content.stickers.length, Math.max(0, msg.index))
        : (index < 0 ? content.stickers.length : index);
      content.stickers.splice(at, 0, sticker);
      return { op, sticker, index: at };
    }
    case 'sticker.remove': {
      check(!draft.active && typeof msg.stickerId === 'string' && HEX.test(msg.stickerId));
      content.stickers = content.stickers.filter(s => s.id !== msg.stickerId);
      return { op, stickerId: msg.stickerId };
    }
    default:
      throw new Error('unknown_ink_operation');
  }
}

module.exports = { apply, check, digest, makeDraft, HEX };
