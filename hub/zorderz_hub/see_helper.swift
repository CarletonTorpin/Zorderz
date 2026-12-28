// The photo reader's helper on macOS: Apple's own text recognition (Vision) and a redraw of the picture. Built once on
// the hub computer by `python -m zorderz_hub see build` (swiftc -O) into <hub home>/see/bin/see-helper.
//
//   see-helper read <px> [languages]
//                            the picture on standard input -> one line of JSON:
//                            {"ok": true, "ms": .., "w": .., "h": .., "lines": [..], "small": "<JPEG, base64>"}
//                            lines: the text that was read, at the picture's own size (at most 2048 px);
//                            small: the same picture redrawn as plain sRGB pixels, no larger than <px>, as a JPEG;
//                            languages: language tags with commas between them ("en-US,fr-FR"); without them, en-US
//   see-helper shrink <px>   the picture on standard input -> {"ok": true, "small": "<JPEG, base64>"} (no text reader)
//   the picture unreadable   {"ok": false, "why": "picture"}   exit 1  (that photo's own fault)
//   the text reader failed   {"ok": false, "why": "reader"}    exit 3  (this computer's trouble: tried again later)
//
// It opens no network connection and no file: it reads its standard input and writes one line to its standard output.
// Exit code: 0 done, 1 the picture could not be read, 2 called wrongly, 3 the text reader failed.

import Foundation
import ImageIO
import CoreGraphics
import Vision

let MAX_IN = 8 * 1024 * 1024         // anything larger is not read
let TEXT_MAX_PX = 2048               // the text is read at the picture's own size, up to this

func emit(_ obj: [String: Any]) {
    if let data = try? JSONSerialization.data(withJSONObject: obj, options: []),
       let text = String(data: data, encoding: .utf8) {
        print(text)
    } else {
        print("{\"ok\": false}")
    }
    fflush(nil)
}

func fail(_ why: String = "picture") -> Never {
    emit(["ok": false, "why": why])
    exit(why == "picture" ? 1 : 3)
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

// The picture with its own orientation tag applied, no larger than asked.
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

// Drawn again on white as plain sRGB pixels, so nothing of the original file comes along.
func plainSRGB(_ img: CGImage) -> CGImage? {
    guard let space = CGColorSpace(name: CGColorSpace.sRGB) else { return nil }
    let w = img.width
    let h = img.height
    guard let ctx = CGContext(data: nil, width: w, height: h, bitsPerComponent: 8, bytesPerRow: 0, space: space,
                              bitmapInfo: CGImageAlphaInfo.noneSkipLast.rawValue) else { return nil }
    let box = CGRect(x: 0, y: 0, width: w, height: h)
    ctx.setFillColor(red: 1.0, green: 1.0, blue: 1.0, alpha: 1.0)
    ctx.fill(box)
    ctx.interpolationQuality = .high
    ctx.draw(img, in: box)
    return ctx.makeImage()
}

// A JPEG in memory.
func jpegData(_ img: CGImage, _ quality: Double) -> Data? {
    let out = NSMutableData()
    guard let dst = CGImageDestinationCreateWithData(out as CFMutableData, "public.jpeg" as CFString, 1, nil) else {
        return nil
    }
    let props: [CFString: Any] = [kCGImageDestinationLossyCompressionQuality: quality]
    CGImageDestinationAddImage(dst, img, props as CFDictionary)
    if !CGImageDestinationFinalize(dst) { return nil }
    return out as Data
}

// The lines of text Vision finds, or nil when the reader itself failed.
func readText(_ img: CGImage, _ languages: [String]) -> [String]? {
    let request = VNRecognizeTextRequest()
    request.recognitionLevel = .accurate
    request.usesLanguageCorrection = false       // a name is read as it is printed, never as the word it resembles
    request.recognitionLanguages = languages
    let handler = VNImageRequestHandler(cgImage: img, options: [:])
    do {
        try handler.perform([request])
    } catch {
        return nil
    }
    var lines: [String] = []
    for one in request.results ?? [] {
        if let best = one.topCandidates(1).first {
            lines.append(best.string)
        }
    }
    return lines
}

func small(_ data: Data, _ px: Int) -> String? {
    guard let up = upright(data, px), let flat = plainSRGB(up), let jpg = jpegData(flat, 0.85) else { return nil }
    return jpg.base64EncodedString()
}

let args = CommandLine.arguments
if args.count < 3 {
    FileHandle.standardError.write("usage: see-helper read|shrink <px> [languages]\n".data(using: .utf8)!)
    exit(2)
}
let mode = args[1]
guard let px = Int(args[2]), px >= 64, px <= 4096 else {
    FileHandle.standardError.write("see-helper: <px> must be 64 to 4096\n".data(using: .utf8)!)
    exit(2)
}
var languages = ["en-US"]
if args.count > 3 {
    let named = args[3].split(separator: ",").map { String($0) }
    if !named.isEmpty { languages = named }
}
let input = readStdin()
if input.isEmpty { fail("picture") }

if mode == "shrink" {
    guard let s = small(input, px) else { fail("picture") }
    emit(["ok": true, "small": s])
    exit(0)
}
if mode != "read" {
    exit(2)
}
var result: [String: Any] = ["ok": false, "why": "picture"]
autoreleasepool {
    guard let up = upright(input, TEXT_MAX_PX), let flat = plainSRGB(up) else { return }
    let started = Date()
    guard let lines = readText(flat, languages) else {
        result = ["ok": false, "why": "reader"]
        return
    }
    let ms = Int(Date().timeIntervalSince(started) * 1000.0)
    guard let s = small(input, px) else { return }
    result = ["ok": true, "ms": ms, "w": flat.width, "h": flat.height, "lines": lines, "small": s]
}
if (result["ok"] as? Bool) != true { fail((result["why"] as? String) ?? "picture") }
emit(result)
exit(0)
