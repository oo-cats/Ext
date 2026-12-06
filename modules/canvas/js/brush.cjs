'use strict';

module.exports = function createBrush(getStroke) {
  function outline(stroke, complete = true) {
    const simulatePressure = stroke.pointerType !== 'pen';
    const points = simulatePressure ? stroke.points.map(([x, y]) => [x, y]) : stroke.points;
    return getStroke(points, {
      size: stroke.size,
      thinning: stroke.tool === 'eraser' ? 0 : 0.65,
      smoothing: 0.5,
      streamline: 0.45,
      simulatePressure,
      last: complete,
    });
  }

  function drawStroke(context, stroke, complete = true) {
    if (['line', 'rect', 'ellipse'].includes(stroke.tool)) {
      const [x, y] = stroke.points[0];
      const [endX, endY] = stroke.points.at(-1);
      context.save();
      context.strokeStyle = stroke.color;
      context.lineWidth = stroke.size;
      context.lineCap = 'round';
      context.beginPath();
      if (stroke.tool === 'line') {
        context.moveTo(x, y);
        context.lineTo(endX, endY);
      } else if (stroke.tool === 'rect') {
        context.rect(x, y, endX - x, endY - y);
      } else {
        context.ellipse((x + endX) / 2, (y + endY) / 2, Math.abs(endX - x) / 2, Math.abs(endY - y) / 2, 0, 0, 2 * Math.PI);
      }
      context.stroke();
      context.restore();
      return;
    }
    const points = outline(stroke, complete);
    if (points.length === 0) return;

    const [firstX, firstY] = points[0];
    const [lastX, lastY] = points[points.length - 1];
    context.save();
    context.globalCompositeOperation = stroke.tool === 'eraser' ? 'destination-out' : 'source-over';
    context.fillStyle = stroke.color;
    context.beginPath();
    context.moveTo((lastX + firstX) / 2, (lastY + firstY) / 2);
    for (let i = 0; i < points.length; i++) {
      const [x, y] = points[i];
      const [nextX, nextY] = points[(i + 1) % points.length];
      context.quadraticCurveTo(x, y, (x + nextX) / 2, (y + nextY) / 2);
    }
    context.closePath();
    context.fill();
    context.restore();
  }

  return { outline, drawStroke };
};
