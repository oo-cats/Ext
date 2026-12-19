'use strict';

const http = require('node:http');
const { createHmac, randomUUID } = require('node:crypto');
const { WebSocketServer, WebSocket } = require('ws');
const { apply, check, digest, makeDraft } = require('./protocol.cjs');

const listen = process.env.EXT_CANVAS_LISTEN || '127.0.0.1:8893';
const origin = new URL(process.env.EXT_CANVAS_ORIGIN).origin;
const phpUrl = new URL(process.env.EXT_CANVAS_PHP_URL);
const internalKey = process.env.EXT_CANVAS_INTERNAL_KEY;
const checkpointKey = process.env.EXT_CANVAS_CHECKPOINT_KEY;
check(internalKey?.length >= 32 && checkpointKey?.length >= 32, 'canvas_keys_required');
check(/^https?:$/.test(phpUrl.protocol), 'invalid_php_url');
const SUBPROTOCOL = 'ext-canvas-v1';
const MAX_QUEUE = 524288;
const boards = new Map();

const server = http.createServer((request, response) => {
  response.writeHead(request.url === '/health' ? 200 : 404);
  response.end();
});
const wss = new WebSocketServer({ noServer: true, clientTracking: true, perMessageDeflate: false, maxPayload: 16384,
  handleProtocols: protocols => protocols.has(SUBPROTOCOL) ? SUBPROTOCOL : false });

function wire(socket, data) {
  if (socket.readyState !== WebSocket.OPEN) return;
  const frame = typeof data === 'string' ? data : JSON.stringify({ v: 1, ...data });
  if (socket.snapshotOutput) {
    const queue = socket.snapshotOutput;
    queue.bytes += Buffer.byteLength(frame);
    if (queue.bytes > MAX_QUEUE) socket.close(1013, 'snapshot');
    else queue.pending.push(frame);
  } else if (socket.bufferedAmount > MAX_QUEUE) {
    socket.close(1013, 'snapshot');
  } else {
    socket.send(frame);
  }
}

function publish(board, message) {
  const wireData = JSON.stringify({ v: 1, cursor: ++board.cursor, ...message });
  const bytes = Buffer.byteLength(wireData);
  board.ring.push({ cursor: board.cursor, wire: wireData, time: Date.now(), bytes });
  board.bytes += bytes;
  while (board.ring.length > 6000 || board.bytes > 8388608 || board.ring[0]?.time < Date.now() - 60000) {
    board.bytes -= board.ring.shift().bytes;
  }
  for (const s of board.connections) if (s.streams?.includes('ink')) wire(s, wireData);
  return board.cursor;
}

function resetReplay(board) {
  board.epoch = randomUUID();
  board.cursor = 0;
  board.bytes = 0;
  board.ring = [];
}

function snapshot(socket, board) {
  if (socket.readyState !== WebSocket.OPEN) return;
  const cursor = board.cursor;
  const epoch = board.epoch;
  const rows = [...board.drafts.values()].map(draft => Buffer.from(JSON.stringify({
    leaseId: draft.leaseId, leaseRevision: draft.leaseRevision, layerId: draft.layerId, draftId: draft.draftId,
    throughOpSeq: draft.seq, savedOpSeq: draft.savedOpSeq, draftRevision: draft.draftRevision,
    content: draft.content, active: draft.active?.stroke ?? null,
  })));
  function* frames() {
    yield { type: 'sync.snapshot.begin', epoch, cursor, count: rows.length };
    for (const [index, payload] of rows.entries()) {
      for (let offset = 0; offset < payload.length; offset += 24000) {
        yield { type: 'sync.snapshot.chunk', draftId: index, chunk: payload.subarray(offset, offset + 24000).toString('base64') };
      }
    }
    yield { type: 'sync.snapshot.end', epoch, cursor };
  }
  const queue = { pending: [], bytes: 0 };
  socket.snapshotOutput = queue;
  const output = frames();
  const sendNext = error => {
    if (error || socket.snapshotOutput !== queue || socket.readyState !== WebSocket.OPEN) return;
    const { value, done } = output.next();
    if (done) {
      socket.snapshotOutput = null;
      for (const frame of queue.pending) wire(socket, frame);
    } else {
      socket.send(JSON.stringify({ v: 1, ...value }), sendNext);
    }
  };
  sendNext();
}

async function internal(path, body) {
  const url = new URL('ext/canvas/internal/' + path, phpUrl);
  const response = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Ext-Canvas-Key': internalKey },
    body: JSON.stringify(body), signal: AbortSignal.timeout(1600), redirect: 'error' });
  if (!response.ok) throw new Error('control_unavailable');
  if (!response.headers.get('content-type')?.includes('application/json') && !response.headers.get('content-type')?.includes('+json')) {
    throw new Error('control_non_json');
  }
  const payload = await response.json();
  check(payload?.data, 'control_invalid_response');
  return payload.data;
}

function applyControl(board, control, checked) {
  let changed = board.sessionId !== control.sessionId || board.generation !== control.generation;
  const versionChanged = board.visibleRevision !== control.visibleRevision || board.headRevision !== control.headRevision;
  const infoChanged = versionChanged || board.periodId !== control.periodId || board.settingsRevision !== control.settingsRevision;
  const danmakuChanged = board.danmakuSeq !== control.danmakuSeq
    || board.danmakuVisibilityRevision !== control.danmakuVisibilityRevision;
  if (changed) board.drafts.clear();
  const next = new Map();
  for (const row of control.snapshot) {
    const before = board.drafts.get(row.leaseId);
    if (!before || before.leaseRevision !== row.leaseRevision || row.savedOpSeq > before.seq) {
      next.set(row.leaseId, makeDraft(row));
      changed = true;
    } else {
      if (before.mediaRevision !== row.mediaRevision) {
        before.content.stickers = before.content.stickers.filter(sticker => row.media.includes(sticker.attachmentId));
        const present = new Set(before.content.stickers.map(s => s.id));
        const newlyShared = row.content?.stickers.filter(s => !before.media.includes(s.attachmentId) && !present.has(s.id)) ?? [];
        before.content.stickers.push(...newlyShared);
        changed = true;
      }
      Object.assign(before, { media: row.media, mediaRevision: row.mediaRevision, draftRevision: row.draftRevision, savedOpSeq: row.savedOpSeq });
      next.set(row.leaseId, before);
    }
  }
  changed ||= next.size !== board.drafts.size;
  Object.assign(board, { drafts: next, generation: control.generation, size: control.settings, sessionId: control.sessionId,
    visibleRevision: control.visibleRevision, headRevision: control.headRevision, periodId: control.periodId,
    settingsRevision: control.settingsRevision, danmakuSeq: control.danmakuSeq,
    danmakuVisibilityRevision: control.danmakuVisibilityRevision, freshUntil: Date.now() + 4000 });
  const boardState = { type: 'board.changed', periodId: board.periodId, settingsRevision: board.settingsRevision,
    visibleRevision: board.visibleRevision, headRevision: board.headRevision };
  if (changed) resetReplay(board);
  for (const socket of board.connections) {
    if (!checked.has(socket.id)) continue;
    const grant = control.allowed[socket.id];
    if (!grant || grant.refresh || (socket.grant.streams.includes('ink') && !grant.streams.includes('ink'))) {
      if (grant?.refresh && socket.readySent) {
        socket.snapshotOutput = null;
        wire(socket, boardState);
      }
      socket.streams = [];
      socket.close(1008, 'authorization_changed');
      continue;
    }
    if (socket.streams?.includes('danmaku') && !grant.streams.includes('danmaku')) {
      wire(socket, { type: 'danmaku.disabled' });
    }
    if (!grant.streams.length) {
      socket.streams = [];
      socket.close(1008, 'authorization_changed');
      continue;
    }
    socket.streams = grant.streams;
    if (!socket.readySent) continue;
    if (infoChanged) wire(socket, boardState);
    if (danmakuChanged && socket.streams.includes('danmaku')) {
      wire(socket, { type: 'danmaku.changed', periodId: board.periodId, throughSeq: board.danmakuSeq,
        visibilityRevision: board.danmakuVisibilityRevision, change: control.danmakuChange });
    }
    if ((changed || versionChanged) && socket.streams.includes('ink')) {
      wire(socket, { type: 'room.state', visibleRevision: board.visibleRevision, headRevision: board.headRevision });
      if (changed) snapshot(socket, board);
    }
  }
}

async function refresh(board) {
  if (board.control) return board.control;
  board.control = (async () => {
    const connections = [...board.connections].map(s => ({ connectionId: s.id, ...s.grant }));
    if (!connections.length) return;
    const known = [...board.drafts.values()].map(d => [d.leaseId, d.leaseRevision, d.mediaRevision, d.seq]);
    applyControl(board, await internal('control', { boardId: board.id, connections, known,
      knownPeriod: board.periodId, knownVisibilityRevision: board.danmakuVisibilityRevision }),
      new Set(connections.map(connection => connection.connectionId)));
  })().finally(() => { board.control = null; });
  return board.control;
}

async function hello(socket, msg) {
  check(!socket.grant && !socket.handshake && msg.type === 'hello' && msg.v === 1, 'hello_required');
  socket.handshake = true;
  const grant = await internal('redeem', { ticket: msg.ticket });
  if (socket.readyState !== WebSocket.OPEN) return;
  socket.grant = grant;
  let board = boards.get(grant.boardId);
  if (!board) {
    board = { id: grant.boardId, drafts: new Map(), connections: new Set() };
    resetReplay(board);
    boards.set(board.id, board);
  }
  socket.board = board;
  board.connections.add(socket);
  await refresh(board);
  if (!socket.streams && socket.readyState === WebSocket.OPEN) await refresh(board);
  check(socket.streams?.length, 'authorization_changed');
  const since = msg.resume?.cursor;
  const replay = socket.streams.includes('ink') && msg.resume?.epoch === board.epoch && Number.isInteger(since)
    && since >= (board.ring[0]?.cursor ?? board.cursor + 1) - 1 && since <= board.cursor
    && (board.ring[0]?.time ?? Date.now()) >= Date.now() - 60000;
  wire(socket, { type: 'ready', epoch: board.epoch, generation: board.generation, streams: socket.streams,
    visibleRevision: board.visibleRevision, headRevision: board.headRevision, periodId: board.periodId,
    settingsRevision: board.settingsRevision, danmakuSeq: board.danmakuSeq, visibilityRevision: board.danmakuVisibilityRevision });
  socket.readySent = true;
  if (socket.streams.includes('ink')) {
    if (replay) {
      for (const frame of board.ring) if (frame.cursor > since) wire(socket, frame.wire);
      const draft = board.drafts.get(grant.leaseId);
      wire(socket, { type: 'resume.done', throughOpSeq: draft?.seq ?? 0 });
    } else {
      snapshot(socket, board);
    }
  }
}

function ink(socket, msg, raw) {
  const { board, grant } = socket;
  const draft = board.drafts.get(grant.leaseId);
  check(socket.streams.includes('ink') && draft?.leaseRevision === grant.leaseRevision, 'lease_expired');
  if (msg.type === 'checkpoint.request') {
    check(typeof msg.requestId === 'string' && /^[a-f0-9-]{36}$/.test(msg.requestId), 'invalid_frame');
    check(!draft.active && msg.throughOpSeq === draft.seq, 'checkpoint_conflict');
    check(msg.draftRevision === draft.draftRevision && msg.mediaRevision === draft.mediaRevision, 'checkpoint_stale');
    const expiry = Math.floor(Date.now() / 1000) + 60;
    const stamp = JSON.stringify([board.id, board.generation, draft.draftId, grant.leaseId, grant.leaseRevision, draft.draftRevision,
      draft.seq, draft.mediaRevision, digest(draft.content), expiry]);
    wire(socket, { type: 'checkpoint.ready', requestId: msg.requestId, throughOpSeq: draft.seq, syncReceipt: expiry + '.' +
      createHmac('sha256', checkpointKey).update(stamp).digest('hex') });
    return;
  }
  check(msg.type === 'ink.op' && Number.isSafeInteger(msg.opSeq) && msg.opSeq > 0, 'invalid_sequence');
  if (msg.opSeq <= draft.seq) {
    const accepted = draft.accepted.get(msg.opSeq);
    check(accepted?.raw === raw, 'sync_required');
    wire(socket, { type: 'ack', opSeq: msg.opSeq, cursor: accepted.cursor });
    return;
  }
  check(msg.opSeq === draft.seq + 1, 'sync_required');
  const now = Date.now();
  if (!socket.rate || socket.rate.until <= now) socket.rate = { until: now + 1000, count: 0 };
  check(++socket.rate.count <= 100, 'rate_limited');
  const operation = apply(draft, msg, board.size);
  draft.seq = msg.opSeq;
  const cursor = publish(board, { type: 'ink.op', draftId: draft.draftId, layerId: draft.layerId, leaseId: draft.leaseId,
    leaseRevision: draft.leaseRevision, opSeq: msg.opSeq, ...operation });
  draft.accepted.set(msg.opSeq, { raw, cursor });
  if (draft.accepted.size > 512) draft.accepted.delete(draft.accepted.keys().next().value);
  wire(socket, { type: 'ack', opSeq: msg.opSeq, cursor });
}

server.on('upgrade', (request, socket, head) => {
  if (request.url !== '/ext/canvas/live' || request.headers.origin !== origin || wss.clients.size >= 200
    || !(request.headers['sec-websocket-protocol'] ?? '').split(',').map(s => s.trim()).includes(SUBPROTOCOL)) {
    socket.end('HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n');
    return;
  }
  wss.handleUpgrade(request, socket, head, ws => wss.emit('connection', ws));
});

wss.on('connection', socket => {
  socket.id = randomUUID();
  socket.alive = true;
  const timeout = setTimeout(() => { if (!socket.readySent) socket.close(1008, 'hello_timeout'); }, 5000);
  socket.on('error', () => socket.terminate());
  socket.on('pong', () => { socket.alive = true; });
  socket.on('close', () => {
    clearTimeout(timeout);
    socket.board?.connections.delete(socket);
    if (socket.board && !socket.board.connections.size) {
      const board = socket.board;
      setTimeout(() => { if (!board.connections.size && boards.get(board.id) === board) boards.delete(board.id); }, 60000).unref();
    }
  });
  socket.on('message', async (message, binary) => {
    let requestId;
    try {
      check(!binary, 'invalid_frame');
      const raw = message.toString();
      const msg = JSON.parse(raw);
      if (typeof msg?.requestId === 'string' && msg.requestId.length === 36) {
        requestId = msg.requestId;
      }
      if (!socket.readySent) {
        await hello(socket, msg);
        return;
      }
      check(msg?.v === 1 && socket.board.freshUntil > Date.now(), 'control_unavailable');
      if (msg.type === 'room.refresh') {
        if (requestId && !socket.refreshPending) {
          socket.refreshPending = true;
          try {
            const delay = (socket.lastRefresh ?? 0) + 300 - Date.now();
            if (delay > 0) await new Promise(resolve => setTimeout(resolve, delay));
            if (socket.board.control) await socket.board.control;
            socket.lastRefresh = Date.now();
            await refresh(socket.board);
          } finally {
            socket.refreshPending = false;
          }
        } else if (Date.now() - (socket.lastRefresh ?? 0) > 300) {
          socket.lastRefresh = Date.now();
          await refresh(socket.board);
        }
        wire(socket, { type: 'room.refresh.done', requestId });
      } else if (msg.type === 'danmaku.send') {
        wire(socket, { type: 'error', code: 'danmaku_http_required' });
      } else {
        ink(socket, msg, raw);
      }
    } catch (error) {
      const code = /^[a-z_]+$/.test(error.message) ? error.message : 'invalid_frame';
      if (code === 'invalid_frame' && process.env.EXT_CANVAS_FIXTURE_HANDOFF) {
        const where = error.stack?.match(/(?:realtime|protocol)\.cjs:\d+:\d+/)?.[0] ?? 'engine';
        process.stderr.write('Canvas fixture '+error.name+' at '+where+'\n');
      }
      wire(socket, { type: 'error', code, requestId });
      if (!socket.readySent || ['sync_required', 'control_unavailable', 'lease_expired', 'stroke_budget'].includes(code)) socket.close(1008, code);
    }
  });
});

setInterval(() => {
  for (const board of boards.values()) {
    refresh(board).catch(() => {
      if (!board.freshUntil || board.freshUntil <= Date.now()) for (const s of board.connections) s.close(1013, 'control_unavailable');
    });
  }
}, 2000).unref();
setInterval(() => {
  for (const socket of wss.clients) {
    if (!socket.alive) socket.terminate();
    else {
      socket.alive = false;
      socket.ping();
    }
  }
}, 25000).unref();

const split = listen.lastIndexOf(':');
server.listen(Number(listen.slice(split + 1)), listen.slice(0, split));
