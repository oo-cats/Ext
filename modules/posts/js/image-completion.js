(() => {
  'use strict';

  window.ExtEditorCompletion.registerOptions('image', {
    className: 'ExtPosts-image-suggestions',
    label: '图片布局',
    choices: [
      ['width', '60% align=center', '居中展示'],
      ['width', '240px float=right', '右侧环绕'],
      ['width', '', '宽度'],
      ['height', '', '高度'],
      ['align', '', '对齐'],
      ['float', '', '文字环绕'],
      ['fit', '', '裁剪方式'],
      ['width', 'auto', '自动宽度'],
      ['width', '100%', '占满内容宽度'],
      ['width', '60%', '占内容宽度的 60%'],
      ['width', '320px', '宽度 320 像素'],
      ['height', 'auto', '按比例计算高度'],
      ['height', '240px', '高度 240 像素'],
      ['align', 'left', '左对齐'],
      ['align', 'center', '居中'],
      ['align', 'right', '右对齐'],
      ['float', 'left', '浮在左侧'],
      ['float', 'right', '浮在右侧'],
      ['float', 'none', '取消文字环绕'],
      ['fit', 'contain', '完整显示'],
      ['fit', 'cover', '裁切填满'],
    ],
    extraChoices(query) {
      const match = /^(width|height)=([1-9][0-9]{0,3})p?$/.exec(query);
      if (!match) return [];
      const [, name, digits] = match;
      const size = Number(digits);
      const axis = name === 'width' ? '宽度' : '高度';
      const choices = size <= 4096 ? [[name, digits + 'px', axis + ' ' + digits + ' 像素']] : [];
      if (name === 'width' && size <= 100) choices.push([name, digits + '%', '占内容宽度的 ' + digits + '%']);
      return choices;
    },
  });
})();

module.exports = {};
