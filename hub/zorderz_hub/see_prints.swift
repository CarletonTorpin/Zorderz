// The photo match's picture tool on macOS 14 and later: Apple's own picture reading (Vision, "feature print"), a turn and a cut.
// Built once on the hub computer by `python -m zorderz_hub see learn` (swiftc -O) into <hub home>/see/bin/see-prints.
//
//   see-prints               the picture on standard input -> one line of JSON:
//                            {"ok": true, "views": 22, "dim": 768, "revision": 2, "turns": 3, "ms": .., "grey": [width, height],
//                             "jpeg": 0}
//                            and after it, with nothing between: views x dim 32-bit floats, little-endian, view after view; then
//                            turns x dim floats, the whole picture turned one, two and three quarters to the right; then
//                            width x height bytes, the picture in grey (0 black, 255 white), row after row from the top
//   see-prints --turn 2      the same for the picture turned that many quarters to the right first (1 to 3), with "turns": 0, and
//                            after the grey the turned picture itself, a JPEG of "jpeg" bytes, no larger than 1024 px
//   see-prints --turn 0      as without --turn, and the JPEG comes too
//   see-prints --cut 120 300 480 710
//                            no numbers: a piece of the picture, from x 120 and y 300 to x 480 and y 710 (thousandths of its
//                            width and height, from the top left), drawn 640 px long: {"ok": true, "jpeg": bytes}, then the JPEG
//   the picture unreadable   {"ok": false, "why": "picture"}   exit 1
//   Vision failed            {"ok": false, "why": "reader"}    exit 3
//   anything else asked      {"ok": false, "why": "asked"}     exit 2
//
// The 22 views: the whole picture; its two square halves, its middle, and 2 x 3 tiles of 60 % of its short side; 3 x 4 tiles of
// 40 %. A program of your own (see.match_helper) answers the same way: 22 views, a dim of its own (64 to 4096), and a whole number
// of its own as revision, another one whenever its numbers change; "turns" and "grey" may be 0 and [0, 0], and then no photo is
// put upright and nothing is measured.
//
// It opens no network connection and no file: it reads its standard input and writes to its standard output.

import Foundation
import ImageIO
import CoreGraphics
import Vision

let MAX_IN = 64 * 1024 * 1024        // a reading sends at most 2 MB, `see learn` whole photos; anything larger is not read
let MAX_PX = 1024                    // what the website sends the reader: every picture is read at this size
let PIECE_PX = 640                   // a piece that is cut out, along its longer side

func emit(_ obj: [String: Any]) {
    if let data = try? JSONSerialization.data(withJSONObject: obj, options: []),
       let text = String(data: data, encoding: .utf8) {
        FileHandle.standardOutput.write((text + "\n").data(using: .utf8)!)
    } else {
        FileHandle.standardOutput.write("{\"ok\": false}\n".data(using: .utf8)!)
    }
}

func fail(_ why: String) -> Never {
    emit(["ok": false, "why": why])
    exit(why == "picture" ? 1 : why == "asked" ? 2 : 3)
}

func readStdin() -> Data {
    var data = Data()
    while true {
        let chunk = FileHandle.standardInput.readData(ofLength: 65536)
        if chunk.isEmpty { break }
        data.append(chunk)
        if data.count > MAX_IN { fail("picture") }
    }
    return data
}

func upright(_ data: Data, _ maxPx: Int) -> CGImage? {
    guard let src = CGImageSourceCreateWithData(data as CFData, nil) else { return nil }
    let opts: [CFString: Any] = [
        kCGImageSourceCreateThumbnailFromImageAlways: true,
        kCGImageSourceCreateThumbnailWithTransform: true,
        kCGImageSourceThumbnailMaxPixelSize: maxPx,
        kCGImageSourceShouldCacheImmediately: true
    ]
    return CGImageSourceCreateThumbnailAtIndex(src, 0, opts as CFDictionary)
}

func plainSRGB(_ img: CGImage) -> CGImage? {
    guard let space = CGColorSpace(name: CGColorSpace.sRGB) else { return nil }
    guard let ctx = CGContext(data: nil, width: img.width, height: img.height, bitsPerComponent: 8, bytesPerRow: 0,
                              space: space, bitmapInfo: CGImageAlphaInfo.noneSkipLast.rawValue) else { return nil }
    let box = CGRect(x: 0, y: 0, width: img.width, height: img.height)
    ctx.setFillColor(red: 1.0, green: 1.0, blue: 1.0, alpha: 1.0)
    ctx.fill(box)
    ctx.interpolationQuality = .high
    ctx.draw(img, in: box)
    return ctx.makeImage()
}

// The picture turned so many quarters to the right, dot for dot. The drawing counts y from the bottom, so a turn to the
// right is a negative angle.
func turned(_ img: CGImage, _ quarters: Int) -> CGImage? {
    if quarters == 0 { return img }
    let w = img.width
    let h = img.height
    let across = quarters == 2 ? w : h
    let down = quarters == 2 ? h : w
    guard let space = CGColorSpace(name: CGColorSpace.sRGB) else { return nil }
    guard let ctx = CGContext(data: nil, width: across, height: down, bitsPerComponent: 8, bytesPerRow: 0,
                              space: space, bitmapInfo: CGImageAlphaInfo.noneSkipLast.rawValue) else { return nil }
    ctx.interpolationQuality = .none
    ctx.translateBy(x: CGFloat(across) / 2.0, y: CGFloat(down) / 2.0)
    ctx.rotate(by: -CGFloat(quarters) * CGFloat.pi / 2.0)
    ctx.draw(img, in: CGRect(x: -CGFloat(w) / 2.0, y: -CGFloat(h) / 2.0, width: CGFloat(w), height: CGFloat(h)))
    return ctx.makeImage()
}

func jpeg(_ img: CGImage) -> Data? {
    let out = NSMutableData()
    guard let dest = CGImageDestinationCreateWithData(out, "public.jpeg" as CFString, 1, nil) else { return nil }
    CGImageDestinationAddImage(dest, img, [kCGImageDestinationLossyCompressionQuality: 0.9] as CFDictionary)
    return CGImageDestinationFinalize(dest) ? out as Data : nil
}

// A piece of the picture, larger: box is x1, y1, x2, y2 in thousandths, y from the top.
func piece(_ img: CGImage, _ box: [Int]) -> CGImage? {
    let w = Double(img.width) / 1000.0
    let h = Double(img.height) / 1000.0
    let all = CGRect(x: 0, y: 0, width: img.width, height: img.height)
    let want = CGRect(x: Double(box[0]) * w, y: Double(box[1]) * h, width: Double(box[2] - box[0]) * w,
                      height: Double(box[3] - box[1]) * h).integral.intersection(all)
    guard want.width >= 8, want.height >= 8, let part = img.cropping(to: want) else { return nil }
    let larger = Double(PIECE_PX) / Double(max(part.width, part.height))
    let pw = max(1, Int((Double(part.width) * larger).rounded()))
    let ph = max(1, Int((Double(part.height) * larger).rounded()))
    guard let space = CGColorSpace(name: CGColorSpace.sRGB) else { return nil }
    guard let ctx = CGContext(data: nil, width: pw, height: ph, bitsPerComponent: 8, bytesPerRow: 0,
                              space: space, bitmapInfo: CGImageAlphaInfo.noneSkipLast.rawValue) else { return nil }
    ctx.interpolationQuality = .high
    ctx.draw(part, in: CGRect(x: 0, y: 0, width: pw, height: ph))
    return ctx.makeImage()
}

// The views as x, y (from the top), width and height, in dots.
func views(_ w: Double, _ h: Double) -> [[Double]] {
    let q = min(w, h)
    var v: [[Double]] = [[0.0, 0.0, w, h]]
    if h >= w {
        v.append([0.0, 0.0, w, w])
        v.append([0.0, h - w, w, w])
    } else {
        v.append([0.0, 0.0, h, h])
        v.append([w - h, 0.0, h, h])
    }
    let c = q * 0.55
    v.append([(w - c) / 2.0, (h - c) / 2.0, c, c])
    let parts: [Double] = [0.6, 0.4]
    let shortSide: [Int] = [2, 3]
    let longSide: [Int] = [3, 4]
    for k in 0..<2 {
        let t = q * parts[k]
        let nx = h >= w ? shortSide[k] : longSide[k]
        let ny = h >= w ? longSide[k] : shortSide[k]
        for iy in 0..<ny {
            for ix in 0..<nx {
                let x = Double(ix) * (w - t) / Double(nx - 1)
                let y = Double(iy) * (h - t) / Double(ny - 1)
                v.append([x, y, t, t])
            }
        }
    }
    return v
}

func prints(_ img: CGImage, _ only: Int = 22) -> [Data]? {
    let w = Double(img.width)
    let h = Double(img.height)
    var requests: [VNGenerateImageFeaturePrintRequest] = []
    let all = Array(views(w, h).prefix(only))
    for i in 0..<all.count {
        let v = all[i]
        let r = VNGenerateImageFeaturePrintRequest()
        r.revision = VNGenerateImageFeaturePrintRequestRevision2     // named, so that a new macOS does not change the numbers
        if i == 0 {
            r.imageCropAndScaleOption = .scaleFit
        } else {
            r.imageCropAndScaleOption = .scaleFill
            let x = max(0.0, min(1.0, v[0] / w))
            let y = max(0.0, min(1.0, 1.0 - (v[1] + v[3]) / h))
            let ww = min(1.0 - x, v[2] / w)
            let hh = min(1.0 - y, v[3] / h)
            r.regionOfInterest = CGRect(x: x, y: y, width: ww, height: hh)
        }
        requests.append(r)
    }
    let handler = VNImageRequestHandler(cgImage: img, options: [:])
    do {
        try handler.perform(requests)
    } catch {
        return nil
    }
    var out: [Data] = []
    for r in requests {
        guard let o = r.results?.first else { return nil }
        if o.elementType != .float || o.elementCount <= 0 || o.data.count != o.elementCount * 4 { return nil }
        if let one = out.first, one.count != o.data.count { return nil }
        out.append(o.data)
    }
    return out
}

func grey(_ img: CGImage) -> Data? {
    let w = img.width
    let h = img.height
    guard let ctx = CGContext(data: nil, width: w, height: h, bitsPerComponent: 8, bytesPerRow: w,
                              space: CGColorSpaceCreateDeviceGray(), bitmapInfo: CGImageAlphaInfo.none.rawValue) else { return nil }
    ctx.draw(img, in: CGRect(x: 0, y: 0, width: w, height: h))
    guard let dots = ctx.data else { return nil }
    return Data(bytes: dots, count: w * h)
}

let asked = Array(CommandLine.arguments.dropFirst())
var quarters = 0
var cut: [Int] = []
if asked.first == "--turn" {
    guard asked.count == 2, let q = Int(asked[1]), q >= 0, q <= 3 else { fail("asked") }
    quarters = q
} else if asked.first == "--cut" {
    cut = asked.dropFirst().compactMap { Int($0) }
    guard asked.count == 5, cut.count == 4, cut.allSatisfy({ $0 >= 0 && $0 <= 1000 }), cut[0] < cut[2], cut[1] < cut[3]
    else { fail("asked") }
} else if !asked.isEmpty {
    fail("asked")
}
let input = readStdin()
if input.isEmpty { fail("picture") }
guard let up = upright(input, MAX_PX), let flat = plainSRGB(up), let stands = turned(flat, quarters) else { fail("picture") }
if !cut.isEmpty {
    guard let part = piece(stands, cut), let copy = jpeg(part) else { fail("picture") }
    emit(["ok": true, "jpeg": copy.count])
    FileHandle.standardOutput.write(copy)
    exit(0)
}
let began = Date()
guard let got = prints(stands), let one = got.first else { fail("reader") }
var ways: [Data] = []                           // without them the photo is taken to stand upright
if quarters == 0 {
    for q in 1...3 {
        if let way = turned(flat, q), let whole = prints(way, 1), let d = whole.first, d.count == one.count { ways.append(d) }
    }
    if ways.count != 3 { ways = [] }
}
let dots = grey(stands) ?? Data()               // without it the photo is matched all the same, and nothing is measured
let copy = asked.isEmpty ? Data() : (jpeg(stands) ?? Data())
emit(["ok": true, "views": got.count, "dim": one.count / 4, "revision": VNGenerateImageFeaturePrintRequestRevision2,
      "turns": ways.count, "ms": Int(Date().timeIntervalSince(began) * 1000.0),
      "grey": dots.isEmpty ? [0, 0] : [stands.width, stands.height], "jpeg": copy.count])
for d in got + ways {
    FileHandle.standardOutput.write(d)
}
FileHandle.standardOutput.write(dots)
FileHandle.standardOutput.write(copy)
exit(0)
