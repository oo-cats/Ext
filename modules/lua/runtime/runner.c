#define _GNU_SOURCE

#include <dirent.h>
#include <errno.h>
#include <limits.h>
#include <math.h>
#include <stdbool.h>
#include <stddef.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/resource.h>
#include <sys/syscall.h>
#include <unistd.h>

#include <jansson.h>
#include <lauxlib.h>
#include <lua.h>
#include <lualib.h>
#include <seccomp.h>

#if LUA_VERSION_NUM != 505
#error "Ext scripting requires Lua 5.5"
#endif
_Static_assert(sizeof(lua_Integer) >= sizeof(json_int_t), "Lua integers must cover JSON integers");

enum {
    FRAME_BYTES = 262144,
    SOURCE_BYTES = 65536,
    MAX_DEPTH = 32,
    MAX_VALUES = 8192,
    MAX_APIS = 512,
    MAX_API_NAME = 96,
    MAX_CALLS = 1024,
    MAX_INSTRUCTIONS = 50000000,
    MIN_LUA_BYTES = 65536,
    MAX_LUA_BYTES = 64 * 1024 * 1024,
};

static const char object_type[] = "ext.json.object";
static const char array_type[] = "ext.json.array";
static char null_marker;
static char frame[FRAME_BYTES + 1];

typedef struct {
    char buffer[4096];
    size_t cursor;
    size_t length;
} Input;

typedef struct {
    Input input;
    json_t *request;
    json_t *reply;
    size_t allocated;
    size_t memory_limit;
    int instructions;
    int hook_step;
    int next_call;
    bool handler_active;
    const char *error_code;
} Runtime;

typedef struct {
    unsigned values;
    size_t bytes;
    const void *ancestors[MAX_DEPTH];
} Conversion;

static bool write_all(const char *bytes, size_t size)
{
    while (size > 0) {
        ssize_t written = write(STDOUT_FILENO, bytes, size);
        if (written < 0 && errno == EINTR) {
            continue;
        }
        if (written <= 0) {
            return false;
        }
        bytes += written;
        size -= (size_t) written;
    }
    return true;
}

static bool write_json(const json_t *message)
{
    size_t length = json_dumpb(message, frame, FRAME_BYTES, JSON_COMPACT);
    if (length == 0 || length > FRAME_BYTES) {
        return false;
    }
    frame[length] = '\n';
    return write_all(frame, length + 1);
}

static json_t *read_json(Input *input)
{
    size_t length = 0;
    for (;;) {
        if (input->cursor == input->length) {
            ssize_t count;
            do {
                count = read(STDIN_FILENO, input->buffer, sizeof input->buffer);
            } while (count < 0 && errno == EINTR);
            if (count <= 0) {
                return NULL;
            }
            input->cursor = 0;
            input->length = (size_t) count;
        }
        const char *start = input->buffer + input->cursor;
        size_t available = input->length - input->cursor;
        const char *end = memchr(start, '\n', available);
        size_t part = end ? (size_t) (end - start) : available;
        if (part > FRAME_BYTES - length) {
            return NULL;
        }
        memcpy(frame + length, start, part);
        length += part;
        input->cursor += part;
        if (end != NULL) {
            input->cursor++;
            return json_loadb(frame, length, JSON_REJECT_DUPLICATES | JSON_ALLOW_NUL, NULL);
        }
    }
}

static void respond_error(const char *code, const char *message, size_t length)
{
    json_t *response = json_pack("{s:s,s:s}", "type", "error", "error", code);
    if (response != NULL) {
        if (message != NULL) {
            size_t limit = length < 1024 ? length : 1024;
            json_t *detail = json_stringn(message, limit);
            if (detail != NULL) {
                json_object_set_new(response, "message", detail);
            }
        }
        bool written = write_json(response);
        json_decref(response);
        if (written) {
            return;
        }
    }
    static const char fallback[] = "{\"type\":\"error\",\"error\":\"runner_failed\"}\n";
    write_all(fallback, sizeof fallback - 1);
}

static bool limit_resource(int resource, rlim_t limit)
{
    struct rlimit current;
    if (getrlimit(resource, &current) != 0) {
        return false;
    }
    if (limit < current.rlim_max) {
        current.rlim_max = limit;
    }
    if (limit < current.rlim_cur) {
        current.rlim_cur = limit;
    }
    return setrlimit(resource, &current) == 0;
}

static bool close_inherited_files(void)
{
#ifdef SYS_close_range
    if (syscall(SYS_close_range, 3U, UINT_MAX, 0U) == 0) {
        return true;
    }
#endif
    DIR *files = opendir("/proc/self/fd");
    if (files == NULL) {
        return false;
    }
    int directory_fd = dirfd(files);
    struct dirent *entry;
    bool success;
    for (;;) {
        errno = 0;
        entry = readdir(files);
        if (entry == NULL) {
            success = errno == 0;
            break;
        }
        char *end;
        long fd = strtol(entry->d_name, &end, 10);
        if (*end == '\0' && fd >= 3 && fd <= INT_MAX && fd != directory_fd) {
            (void) close((int) fd);
        }
    }
    closedir(files);
    return success;
}

static bool isolate(void)
{
    if (!close_inherited_files() || clearenv() != 0
        || !limit_resource(RLIMIT_CORE, 0)
        || !limit_resource(RLIMIT_AS, 192 * 1024 * 1024)
        || !limit_resource(RLIMIT_CPU, 3)) {
        return false;
    }
    scmp_filter_ctx filter = seccomp_init(SCMP_ACT_KILL_PROCESS);
    if (filter == NULL) {
        return false;
    }
    const int calls[] = {
        SCMP_SYS(brk), SCMP_SYS(mmap), SCMP_SYS(mprotect), SCMP_SYS(mremap),
        SCMP_SYS(munmap), SCMP_SYS(madvise), SCMP_SYS(futex),
        SCMP_SYS(rt_sigreturn), SCMP_SYS(exit), SCMP_SYS(exit_group),
    };
    bool success = true;
    for (size_t i = 0; i < sizeof calls / sizeof *calls && success; i++) {
        success = seccomp_rule_add(filter, SCMP_ACT_ALLOW, calls[i], 0) == 0;
    }
    success = success
        && seccomp_rule_add(filter, SCMP_ACT_ALLOW, SCMP_SYS(read), 1,
            SCMP_A0(SCMP_CMP_EQ, STDIN_FILENO)) == 0
        && seccomp_rule_add(filter, SCMP_ACT_ALLOW, SCMP_SYS(write), 1,
            SCMP_A0(SCMP_CMP_EQ, STDOUT_FILENO)) == 0
        && seccomp_load(filter) == 0;
    seccomp_release(filter);
    return success;
}

static void *lua_allocate(void *data, void *pointer, size_t old_size, size_t new_size)
{
    Runtime *runtime = data;
    size_t old_bytes = pointer != NULL ? old_size : 0;
    if (new_size == 0) {
        free(pointer);
        runtime->allocated -= old_bytes;
        return NULL;
    }
    if (new_size > old_bytes && new_size - old_bytes > runtime->memory_limit - runtime->allocated) {
        return NULL;
    }
    void *updated = realloc(pointer, new_size);
    if (updated != NULL) {
        runtime->allocated = runtime->allocated - old_bytes + new_size;
    }
    return updated;
}

static void on_instruction(lua_State *state, lua_Debug *event)
{
    (void) event;
    Runtime *runtime = *(Runtime **) lua_getextraspace(state);
    runtime->instructions -= runtime->hook_step;
    if (runtime->instructions <= 0) {
        runtime->error_code = "instruction_limit";
        luaL_error(state, "Lua instruction budget exhausted");
    }
    if (runtime->instructions < runtime->hook_step) {
        runtime->hook_step = runtime->instructions;
        lua_sethook(state, on_instruction, LUA_MASKCOUNT, runtime->hook_step);
    }
}

static void push_json(lua_State *state, json_t *item, unsigned depth, unsigned *items)
{
    if (depth >= MAX_DEPTH || ++*items > MAX_VALUES || !lua_checkstack(state, 4)) {
        luaL_error(state, "JSON nesting or item limit exceeded");
    }
    if (json_is_null(item)) {
        lua_pushlightuserdata(state, &null_marker);
    } else if (json_is_boolean(item)) {
        lua_pushboolean(state, json_is_true(item));
    } else if (json_is_integer(item)) {
        lua_pushinteger(state, (lua_Integer) json_integer_value(item));
    } else if (json_is_real(item)) {
        lua_pushnumber(state, json_real_value(item));
    } else if (json_is_string(item)) {
        lua_pushlstring(state, json_string_value(item), json_string_length(item));
    } else if (json_is_array(item)) {
        size_t size = json_array_size(item);
        if (size > MAX_VALUES) {
            luaL_error(state, "JSON array item limit exceeded");
        }
        lua_createtable(state, (int) size, 0);
        luaL_setmetatable(state, array_type);
        for (size_t i = 0; i < size; i++) {
            push_json(state, json_array_get(item, i), depth + 1, items);
            lua_rawseti(state, -2, (lua_Integer) i + 1);
        }
    } else if (json_is_object(item)) {
        size_t size = json_object_size(item);
        if (size > MAX_VALUES) {
            luaL_error(state, "JSON object item limit exceeded");
        }
        lua_createtable(state, 0, (int) size);
        luaL_setmetatable(state, object_type);
        const char *key;
        json_t *value;
        json_object_foreach(item, key, value) {
            lua_pushstring(state, key);
            push_json(state, value, depth + 1, items);
            lua_rawset(state, -3);
        }
    } else {
        luaL_error(state, "Invalid JSON value");
    }
}

static bool account_string(Conversion *conversion, size_t length)
{
    if (length > FRAME_BYTES - conversion->bytes) {
        return false;
    }
    conversion->bytes += length;
    return true;
}

static const char *table_shape(lua_State *state, int index)
{
    if (lua_getmetatable(state, index) == 0) {
        return NULL;
    }
    luaL_getmetatable(state, array_type);
    bool is_array = lua_rawequal(state, -2, -1) != 0;
    lua_pop(state, 2);
    return is_array ? array_type : object_type;
}

static json_t *to_json(lua_State *state, int index, unsigned depth, Conversion *conversion);

static json_t *table_to_json(lua_State *state, int index, unsigned depth, Conversion *conversion)
{
    const void *identity = lua_topointer(state, index);
    for (unsigned i = 0; i < depth; i++) {
        if (conversion->ancestors[i] == identity) {
            return NULL;
        }
    }
    conversion->ancestors[depth] = identity;
    const char *shape = table_shape(state, index);
    lua_Integer highest = 0;
    lua_Integer count = 0;

    lua_pushnil(state);
    while (lua_next(state, index) != 0) {
        int type = lua_type(state, -2);
        bool valid = ++count <= MAX_VALUES;
        if (type == LUA_TSTRING && shape != array_type) {
            shape = object_type;
        } else if (lua_isinteger(state, -2) && shape != object_type) {
            lua_Integer key = lua_tointeger(state, -2);
            valid = valid && key >= 1 && key <= MAX_VALUES;
            highest = highest < key ? key : highest;
            shape = array_type;
        } else {
            valid = false;
        }
        if (!valid) {
            lua_pop(state, 2);
            return NULL;
        }
        lua_pop(state, 1);
    }

    if (shape == array_type) {
        if (highest != count) {
            return NULL;
        }
        json_t *result = json_array();
        if (result == NULL) {
            return NULL;
        }
        for (lua_Integer i = 1; i <= count; i++) {
            lua_rawgeti(state, index, i);
            json_t *child = to_json(state, -1, depth + 1, conversion);
            lua_pop(state, 1);
            if (child == NULL || json_array_append_new(result, child) != 0) {
                json_decref(result);
                return NULL;
            }
        }
        return result;
    }

    json_t *result = json_object();
    if (result == NULL) {
        return NULL;
    }
    lua_pushnil(state);
    while (lua_next(state, index) != 0) {
        size_t length;
        const char *key = lua_tolstring(state, -2, &length);
        bool valid = memchr(key, '\0', length) == NULL && account_string(conversion, length);
        json_t *child = valid ? to_json(state, -1, depth + 1, conversion) : NULL;
        if (child == NULL || json_object_set_new(result, key, child) != 0) {
            lua_pop(state, 2);
            json_decref(result);
            return NULL;
        }
        lua_pop(state, 1);
    }
    return result;
}

static json_t *to_json(lua_State *state, int index, unsigned depth, Conversion *conversion)
{
    if (depth >= MAX_DEPTH || ++conversion->values > MAX_VALUES || !lua_checkstack(state, 4)) {
        return NULL;
    }
    index = lua_absindex(state, index);
    switch (lua_type(state, index)) {
    case LUA_TNIL:
        return json_null();
    case LUA_TBOOLEAN:
        return json_boolean(lua_toboolean(state, index));
    case LUA_TNUMBER:
        return lua_isinteger(state, index)
            ? json_integer((json_int_t) lua_tointeger(state, index))
            : json_real((double) lua_tonumber(state, index));
    case LUA_TSTRING: {
        size_t length;
        const char *value = lua_tolstring(state, index, &length);
        return account_string(conversion, length) ? json_stringn(value, length) : NULL;
    }
    case LUA_TLIGHTUSERDATA:
        return lua_touserdata(state, index) == &null_marker ? json_null() : NULL;
    case LUA_TTABLE:
        return table_to_json(state, index, depth, conversion);
    default:
        return NULL;
    }
}

static int api_call(lua_State *state)
{
    Runtime *runtime = lua_touserdata(state, lua_upvalueindex(1));
    const char *name = lua_tostring(state, lua_upvalueindex(2));
    if (!runtime->handler_active) {
        return luaL_error(state, "Business APIs are available in the returned function");
    }
    if (runtime->next_call >= MAX_CALLS) {
        runtime->error_code = "call_limit";
        return luaL_error(state, "API call budget exhausted");
    }
    json_t *arguments = json_array();
    if (arguments == NULL) {
        return luaL_error(state, "Unable to prepare API arguments");
    }
    Conversion conversion = {0};
    for (int index = 1; index <= lua_gettop(state); index++) {
        json_t *value = to_json(state, index, 0, &conversion);
        if (value == NULL || json_array_append_new(arguments, value) != 0) {
            json_decref(arguments);
            runtime->error_code = "serialization_error";
            return luaL_error(state, "API arguments must contain bounded JSON values");
        }
    }
    int id = ++runtime->next_call;
    json_t *request = json_pack("{s:s,s:i,s:s,s:O}",
        "type", "call", "id", id, "name", name, "args", arguments);
    json_decref(arguments);
    bool sent = request != NULL && write_json(request);
    json_decref(request);
    if (!sent) {
        runtime->error_code = "protocol_error";
        return luaL_error(state, "Unable to send API call");
    }
    runtime->reply = read_json(&runtime->input);
    json_t *response_id = json_object_get(runtime->reply, "id");
    json_t *ok = json_object_get(runtime->reply, "ok");
    json_t *value = json_object_get(runtime->reply, "value");
    const char *error = json_string_value(json_object_get(runtime->reply, "error"));
    if (!json_is_integer(response_id) || json_integer_value(response_id) != id || !json_is_boolean(ok)) {
        runtime->error_code = "protocol_error";
        return luaL_error(state, "Invalid API reply");
    }
    if (json_is_true(ok) ? value == NULL : error == NULL) {
        runtime->error_code = "protocol_error";
        return luaL_error(state, "API reply is missing its value or error code");
    }
    if (!json_is_true(ok)) {
        runtime->error_code = "api_error";
        return luaL_error(state, "%s", error);
    }
    unsigned items = 0;
    push_json(state, value, 0, &items);
    json_decref(runtime->reply);
    runtime->reply = NULL;
    return 1;
}

static int array_constructor(lua_State *state)
{
    if (lua_gettop(state) == 0) {
        lua_newtable(state);
    } else {
        luaL_checktype(state, 1, LUA_TTABLE);
        lua_settop(state, 1);
    }
    luaL_setmetatable(state, array_type);
    return 1;
}

static bool api_segment(const char *segment, size_t size)
{
    if (size == 0) {
        return false;
    }
    for (size_t i = 0; i < size; i++) {
        char c = segment[i];
        if (c != '_' && !(c >= 'a' && c <= 'z') && !(c >= 'A' && c <= 'Z')
            && !(i > 0 && c >= '0' && c <= '9')) {
            return false;
        }
    }
    return true;
}

static bool install_api(lua_State *state, Runtime *runtime, int ext, const char *name, size_t length)
{
    if (name == NULL || length == 0 || length > MAX_API_NAME || memchr(name, '\0', length)) {
        return false;
    }
    int before = lua_gettop(state);
    int namespace_index = ext;
    const char *rest = name;
    for (;;) {
        const char *dot = strchr(rest, '.');
        size_t size = dot != NULL ? (size_t) (dot - rest) : strlen(rest);
        char segment[MAX_API_NAME + 1];
        memcpy(segment, rest, size);
        segment[size] = '\0';
        if (!api_segment(segment, size) || !lua_checkstack(state, 4)) {
            return false;
        }
        lua_getfield(state, namespace_index, segment);
        if (dot == NULL) {
            if (!lua_isnil(state, -1)) {
                return false;
            }
            lua_pop(state, 1);
            lua_pushlightuserdata(state, runtime);
            lua_pushstring(state, name);
            lua_pushcclosure(state, api_call, 2);
            lua_setfield(state, namespace_index, segment);
            lua_settop(state, before);
            return true;
        }
        if (lua_isnil(state, -1)) {
            lua_pop(state, 1);
            lua_newtable(state);
            lua_pushvalue(state, -1);
            lua_setfield(state, namespace_index, segment);
        } else if (!lua_istable(state, -1)) {
            return false;
        }
        namespace_index = lua_gettop(state);
        rest = dot + 1;
    }
}

static void expose_library(lua_State *state, int environment, const char *name, lua_CFunction open)
{
    luaL_requiref(state, name, open, 0);
    lua_setfield(state, environment, name);
}

static void remove_field(lua_State *state, int environment, const char *name, const char *field)
{
    lua_getfield(state, environment, name);
    lua_pushnil(state);
    lua_setfield(state, -2, field);
    lua_pop(state, 1);
}

static int evaluate(lua_State *state)
{
    Runtime *runtime = lua_touserdata(state, 1);
    json_t *source = json_object_get(runtime->request, "source");
    int status = luaL_loadbufferx(state, json_string_value(source),
        json_string_length(source), "=script", "t");
    if (status != LUA_OK) {
        runtime->error_code = status == LUA_ERRMEM ? "memory_limit" : "syntax_error";
        return lua_error(state);
    }
    if (json_is_true(json_object_get(runtime->request, "compile_only"))) {
        lua_pushboolean(state, true);
        return 1;
    }

    int chunk = lua_gettop(state);
    luaL_newmetatable(state, object_type);
    luaL_newmetatable(state, array_type);
    lua_pop(state, 2);
    lua_newtable(state);
    int environment = lua_gettop(state);
    luaL_requiref(state, LUA_GNAME, luaopen_base, 0);
    const char *safe_base[] = {
        "assert", "error", "ipairs", "next", "pairs", "rawequal",
        "select", "tonumber", "tostring", "type",
    };
    for (size_t i = 0; i < sizeof safe_base / sizeof *safe_base; i++) {
        lua_getfield(state, -1, safe_base[i]);
        lua_setfield(state, environment, safe_base[i]);
    }
    lua_pop(state, 1);
    expose_library(state, environment, LUA_TABLIBNAME, luaopen_table);
    expose_library(state, environment, LUA_STRLIBNAME, luaopen_string);
    expose_library(state, environment, LUA_MATHLIBNAME, luaopen_math);
    expose_library(state, environment, LUA_UTF8LIBNAME, luaopen_utf8);
    remove_field(state, environment, LUA_STRLIBNAME, "dump");
    remove_field(state, environment, LUA_MATHLIBNAME, "random");
    remove_field(state, environment, LUA_MATHLIBNAME, "randomseed");

    lua_newtable(state);
    int ext = lua_gettop(state);
    lua_pushlightuserdata(state, &null_marker);
    lua_setfield(state, ext, "null");
    lua_pushcfunction(state, array_constructor);
    lua_setfield(state, ext, "array");
    size_t i;
    json_t *name;
    json_array_foreach(json_object_get(runtime->request, "apis"), i, name) {
        if (!install_api(state, runtime, ext, json_string_value(name), json_string_length(name))) {
            runtime->error_code = "protocol_error";
            return luaL_error(state, "Invalid or colliding API name");
        }
    }
    lua_setfield(state, environment, "ext");
    lua_setupvalue(state, chunk, 1);

    runtime->hook_step = runtime->instructions < 1000 ? runtime->instructions : 1000;
    lua_sethook(state, on_instruction, LUA_MASKCOUNT, runtime->hook_step);
    lua_call(state, 0, 1);
    if (!lua_isfunction(state, -1)) {
        return luaL_error(state, "Script must return a function");
    }
    unsigned items = 0;
    push_json(state, json_object_get(runtime->request, "context"), 0, &items);
    runtime->handler_active = true;
    lua_call(state, 1, 1);
    runtime->handler_active = false;
    return 1;
}

static bool parse_request(Runtime *runtime)
{
    runtime->request = read_json(&runtime->input);
    json_t *source = json_object_get(runtime->request, "source");
    json_t *context = json_object_get(runtime->request, "context");
    json_t *apis = json_object_get(runtime->request, "apis");
    json_t *memory = json_object_get(runtime->request, "memory_bytes");
    json_t *instructions = json_object_get(runtime->request, "instructions");
    json_t *compile_only = json_object_get(runtime->request, "compile_only");
    if (!json_is_string(source) || json_string_length(source) > SOURCE_BYTES
        || !json_is_object(context) || !json_is_array(apis) || json_array_size(apis) > MAX_APIS
        || !json_is_integer(memory) || json_integer_value(memory) < MIN_LUA_BYTES
        || json_integer_value(memory) > MAX_LUA_BYTES
        || !json_is_integer(instructions) || json_integer_value(instructions) < 1
        || json_integer_value(instructions) > MAX_INSTRUCTIONS
        || (compile_only != NULL && !json_is_boolean(compile_only))) {
        return false;
    }
    runtime->memory_limit = (size_t) json_integer_value(memory);
    runtime->instructions = (int) json_integer_value(instructions);
    return true;
}

static void run_script(Runtime *runtime, unsigned seed)
{
    lua_State *state = lua_newstate(lua_allocate, runtime, seed);
    if (state == NULL) {
        respond_error("memory_limit", NULL, 0);
        return;
    }
    *(Runtime **) lua_getextraspace(state) = runtime;
    lua_pushcfunction(state, evaluate);
    lua_pushlightuserdata(state, runtime);
    int status = lua_pcall(state, 1, 1, 0);
    if (status != LUA_OK) {
        size_t length = 0;
        const char *detail = lua_type(state, -1) == LUA_TSTRING ? lua_tolstring(state, -1, &length) : NULL;
        const char *code = status == LUA_ERRMEM ? "memory_limit" : runtime->error_code;
        respond_error(code != NULL ? code : "script_error", detail, length);
    } else {
        lua_sethook(state, NULL, 0, 0);
        Conversion conversion = {0};
        json_t *value = to_json(state, -1, 0, &conversion);
        json_t *response = value != NULL ? json_pack("{s:s,s:O}", "type", "result", "value", value) : NULL;
        json_decref(value);
        bool sent = response != NULL && write_json(response);
        json_decref(response);
        if (!sent) {
            static const char message[] = "Result must contain a bounded JSON value";
            respond_error("serialization_error", message, sizeof message - 1);
        }
    }
    lua_close(state);
}

int main(void)
{
    Runtime runtime = {0};
    unsigned seed = luaL_makeseed(NULL);
    // Seed Jansson before its first object is created under the syscall filter.
    json_object_seed(0);
    if (!isolate()) {
        respond_error("isolation_failed", NULL, 0);
        return 1;
    }
    if (parse_request(&runtime)) {
        run_script(&runtime, seed);
    } else {
        static const char message[] = "Invalid initial request";
        respond_error("protocol_error", message, sizeof message - 1);
    }
    json_decref(runtime.reply);
    json_decref(runtime.request);
    return 0;
}
