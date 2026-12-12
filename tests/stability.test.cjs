const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const vm = require('node:vm');

// 在内存中运行单文件看板的实际业务逻辑，不读取本机名单，不连接数据库。
const html = readFileSync(join(__dirname, '..', 'index.html'), 'utf8');
const source = html.match(/<script>([\s\S]*?)<\/script>/)[1];
const init = source.lastIndexOf('      // Initialize');
assert.ok(init > 0);

function board() {
  const listeners = new Set();
  const writes = [];
  const context = {
    location: { protocol: 'https:' }, structuredClone, TextEncoder, writes,
    document: { getElementById: () => ({ classList: { add() {} } }) },
    window: {
      addEventListener: name => listeners.add(name),
      removeEventListener: name => listeners.delete(name)
    }
  };
  const api = vm.runInNewContext(source.slice(0, init) + `
    state = createDefaultState();
    state.classes[0].students.push({ id: 's1', name: '学生甲', recited: [] });
    ui.openStudentId = 's1';
    editDeadline = Date.now() + EDIT_DURATION_MS;
    Object.assign(cloud, { ready: true, token: 'test', revision: '7', confirmed: cloudSnapshot() });
    updateSaveStatus = renderManageModal = renderStudentModal = renderControlsAndStats = renderBoard = () => {};
    closeConfirm = showToast = refreshEditAccess = () => {};
    applyCloudSnapshot = snapshot => { state = sanitizeState(snapshot); };
    syncCloud = () => { cloud.syncRequested = true; };
    cloudApi = (action, request) => new Promise((resolve, reject) => {
      writes.push({ action, ...request.body, resolve, reject });
    });
    return {
      cloud, ui, openManageModal, validateBackup, toggleStudentPassage, setStudentVolumePassages, requireEditAccess,
      current: () => state, expire: () => { editDeadline = 0; }
    };
  })();`, context);
  return { ...api, writes, listeners };
}

const settle = () => new Promise(resolve => setImmediate(resolve));

test('切换展示班级后，重新打开名单管理不沿用旧班和旧筛选', () => {
  const app = board();
  app.ui.openStudentId = null;
  app.openManageModal('students');
  const state = app.current();
  assert.equal(app.ui.manageClassId, state.classes[0].id);
  app.ui.manageOpen = false;
  app.ui.manageStudentSearch = '学生甲';
  state.activeClassId = state.classes[1].id;
  app.openManageModal('students');
  assert.equal(app.ui.manageClassId, state.activeClassId);
  assert.equal(app.ui.manageStudentSearch, '');
});

test('快速勾选时最多只有一个请求在途，下一笔采用最新版本和最终勾选', async () => {
  const app = board();
  const [a,b,c] = app.current().passages.map(p => p.id);
  for (const id of [a,b,c,b]) app.toggleStudentPassage(id);
  assert.equal(app.writes.length, 1);
  assert.equal(app.writes[0].revision, '7');
  assert.deepEqual(app.writes[0].state.classes[0].students[0].recited, [a]);
  assert.equal(app.requireEditAccess(), false);
  assert.ok(app.listeners.has('beforeunload'));
  app.writes[0].resolve({ revision: '8' });
  await settle();
  assert.equal(app.writes.length, 2);
  assert.equal(app.writes[1].revision, '8');
  assert.deepEqual(app.writes[1].state.classes[0].students[0].recited, [a,c]);
  app.writes[1].resolve({ revision: '9' });
  await settle();
  assert.equal(app.cloud.writing, false);
  assert.equal(app.cloud.revision, '9');
  assert.equal(app.listeners.has('beforeunload'), false);
});

test('已确认一笔后发生版本冲突，回退到已确认状态并请求同步，不重放旧队列', async () => {
  const app = board();
  const first = app.current().passages[0].id;
  app.toggleStudentPassage(first);
  app.setStudentVolumePassages('bx1', true);
  app.writes[0].resolve({ revision: '8' });
  await settle();
  app.toggleStudentPassage(first);
  app.writes[1].reject({ status: 409, message: '版本冲突' });
  await settle();
  assert.equal(app.writes.length, 2);
  assert.equal(app.cloud.queued, false);
  assert.equal(app.cloud.syncRequested, true);
  assert.deepEqual([...app.current().classes[0].students[0].recited], [first]);
});

test('编辑到期后不再发送排队的修改', async () => {
  const app = board();
  app.setStudentVolumePassages('bx1', true);
  app.setStudentVolumePassages('bx2', true);
  app.expire();
  app.writes[0].resolve({ revision: '8' });
  await settle();
  // 到期后只应撤销授权，不应再提交第二笔进度。
  assert.deepEqual(app.writes.map(request => request.action), ['save', 'lock']);
  assert.equal(app.cloud.token, null);
  assert.equal(app.current().classes[0].students[0].recited.length, 16);
  assert.equal(app.cloud.syncRequested, true);
  assert.equal(app.listeners.size, 0);
});

test('合法备份可恢复，结构缺失、重复编号和无效记录在覆盖前被拒绝', () => {
  const app = board();
  const valid = structuredClone(app.current());
  valid.classes[0].students[0].recited = [valid.passages[0].id];
  assert.deepEqual(structuredClone(app.validateBackup(valid)), valid);
  for (const change of [
    s => { delete s.classes[0].students; },
    s => { delete s.classes[0].students[0].recited; },
    s => { s.classes[0].students[0].recited = ['unknown']; },
    s => { s.classes[0].students[0].recited.push(s.passages[0].id); },
    s => { s.classes.push(s.classes[0]); },
    s => { s.classes[0].students.push(s.classes[0].students[0]); },
    s => { s.passages[0].volume = 'unknown'; },
    s => { s.passages[0].title = ' '; },
    s => { s.passages.push(s.passages[0]); },
    s => { s.version = 999; }
  ]) {
    const copy = structuredClone(valid);
    change(copy);
    assert.throws(() => app.validateBackup(copy));
  }
  assert.equal(app.writes.length, 0);
  assert.equal(app.current().classes[0].students[0].recited.length, 0);
});
