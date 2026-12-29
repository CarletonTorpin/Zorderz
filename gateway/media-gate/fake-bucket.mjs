/**
 * A stand-in for a Cloudflare R2 bucket, for zdz-media-gate's tests. It keeps R2's rules for multipart uploads (every part
 * but the last the same size, and at least 5 MiB) and hands bytes back in uneven chunks, so that the edges of sealed blocks
 * are crossed in the middle of a chunk. In memory only.
 */
import { createHash } from 'node:crypto';

const MiB = 1024 * 1024;
const tag = (bytes) => createHash('sha256').update(bytes).digest('hex').slice(0, 16);

export class FakeBucket {
  constructor() {
    this.objects = new Map();
    this.uploads = new Map();
    this.made = 0;
  }

  describe(key, o) {
    return { key, size: o.data.length, customMetadata: o.custom, httpMetadata: o.http, uploaded: o.uploaded, etag: o.etag };
  }

  async head(key) {
    const o = this.objects.get(key);
    return o ? this.describe(key, o) : null;
  }

  async get(key, options) {
    const o = this.objects.get(key);
    if (!o) {
      return null;
    }
    const range = options && options.range;
    const bytes = range ? o.data.subarray(range.offset, range.offset + range.length) : o.data;
    this.lastRead = bytes.length;
    const body = new ReadableStream({
      start(controller) {
        for (let at = 0; at < bytes.length;) {
          const n = 1 + Math.floor(Math.random() * 90000);
          controller.enqueue(bytes.slice(at, at + n));
          at += n;
        }
        controller.close();
      },
    });
    return Object.assign(this.describe(key, o), { body });
  }

  async delete(key) {
    this.objects.delete(key);
  }

  async list({ prefix = '', startAfter, cursor, limit = 1000 } = {}) {
    const keys = [...this.objects.keys()].filter((k) => k.startsWith(prefix)).sort();
    let from = 0;
    if (cursor) {
      from = Number(cursor);
    } else if (startAfter) {
      from = keys.findIndex((k) => k > startAfter);
      from = from < 0 ? keys.length : from;
    }
    const page = keys.slice(from, from + limit);
    return { objects: page.map((k) => this.describe(k, this.objects.get(k))), truncated: from + limit < keys.length, cursor: String(from + limit) };
  }

  async createMultipartUpload(key, options) {
    const uploadId = 'upload-' + ++this.made;
    this.uploads.set(uploadId, { key, parts: new Map(), custom: options.customMetadata, http: options.httpMetadata });
    return { key, uploadId };
  }

  resumeMultipartUpload(key, uploadId) {
    const find = () => {
      const u = this.uploads.get(uploadId);
      if (!u || u.key !== key) {
        throw new Error('NoSuchUpload');
      }
      return u;
    };
    return {
      uploadPart: async (n, value) => {
        const bytes = new Uint8Array(value);
        const etag = tag(bytes);
        find().parts.set(n, { bytes, etag });
        return { partNumber: n, etag };
      },
      abort: async () => {
        find();
        this.uploads.delete(uploadId);
      },
      complete: async (list) => {
        const u = find();
        const parts = list.map((p) => {
          const x = u.parts.get(p.partNumber);
          if (!x || x.etag !== p.etag) {
            throw new Error('InvalidPart');
          }
          return x.bytes;
        });
        for (const p of parts.slice(0, -1)) {
          if (p.length < 5 * MiB || p.length !== parts[0].length) {
            throw new Error('EntityTooSmall');
          }
        }
        const data = new Uint8Array(parts.reduce((n, p) => n + p.length, 0));
        let at = 0;
        for (const p of parts) {
          data.set(p, at);
          at += p.length;
        }
        this.objects.set(key, { data, custom: u.custom, http: u.http, uploaded: new Date(), etag: tag(data) });
        this.uploads.delete(uploadId);
        return { key };
      },
    };
  }
}
