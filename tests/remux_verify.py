#!/usr/bin/env python3
"""Validate the real remuxer with decoded PCM and malformed MP4 inputs."""
import argparse
import hashlib
import json
import struct
import subprocess
import tempfile
from pathlib import Path
ROOT=Path(__file__).resolve().parent
def main():
    parser=argparse.ArgumentParser()
    parser.add_argument("--php",type=Path,required=True)
    parser.add_argument("--ffmpeg",type=Path,required=True)
    parser.add_argument("--fixtures",type=Path,required=True)
    args=parser.parse_args()
    checks=0
    def check(value,reason):
        nonlocal checks
        assert value,reason
        checks+=1
    with tempfile.TemporaryDirectory(prefix="alice-remux-verify-") as folder:
        work=Path(folder).resolve()
        assert work.parent==Path(tempfile.gettempdir()).resolve() and work.name.startswith("alice-remux-verify-")
        def run(source,target):
            result=subprocess.run([str(args.php),"-n",str(ROOT/"convert.php"),str(source),str(target)],
                                  capture_output=True,text=True,timeout=10)
            return result.returncode,json.loads(result.stdout)
        def pcm(file):
            return subprocess.check_output([str(args.ffmpeg),"-hide_banner","-loglevel","error",
                "-i",str(file),"-f","md5","-"],text=True).strip()
        records=[]
        for part in ("01","02"):
            source=work/f"part_{part}.mp4";source.write_bytes((args.fixtures/f"part_{part}.mp4").read_bytes())
            target=work/f"part_{part}.flac"
            code,reply=run(source,target)
            check(code==0 and reply["ok"],"Valid MP4 remux")
            check(reply["result"]["samples"]==240000,"Duration preserved")
            check(reply["result"]["transcoded"] is False,"No transcoding")
            check(pcm(target)==pcm(source),"Decoded PCM identity")
            records.append({"part":part,"output_sha256":hashlib.sha256(target.read_bytes()).hexdigest(),
                            "decoded_pcm":pcm(target)})
        original=(work/"part_01.mp4").read_bytes()
        def set_u32(data,offset,value):
            result=bytearray(data);struct.pack_into(">I",result,offset,value);return bytes(result)
        stco=original.index(b"stco");stsc=original.index(b"stsc")
        dfla=original.index(b"dfLa");elst=original.index(b"elst")
        wrong_codec=original.replace(b"fLaC",b"mp4a",1)
        cases={"truncated":original[:-17],"codec":wrong_codec,
               "chunk_outside_mdat":set_u32(original,stco+12,0),
               "sample_description":set_u32(original,stsc+20,2),
               "nonzero_edit":set_u32(original,elst+16,1),
               "trimmed_edit":set_u32(original,elst+12,4998),
               "stream_total_mismatch":set_u32(original,dfla+26,240001),
               "fragmented":original+struct.pack(">I4s",8,b"moof")}
        bad_config=bytearray(original);bad_config[dfla+11]=33;cases["streaminfo_length"]=bytes(bad_config)
        # Quantization at the movie timescale is not an intentional crop.
        rounded=work/'rounded.mp4';rounded.write_bytes(set_u32(original,elst+12,4999));target=work/'rounded.flac'
        code,reply=run(rounded,target)
        check(code==0 and reply['ok'],'One movie tick of rounding accepted')
        check(pcm(target)==pcm(work/'part_01.flac'),'Rounded edit retains exact original PCM')
        for name,data in cases.items():
            source=work/(name+".mp4");source.write_bytes(data)
            target=work/(name+".flac")
            code,reply=run(source,target)
            check(code!=0 and not reply["ok"],"Reject "+name)
            check(not target.exists(),"No partial result "+name)
            check(not list(work.glob(target.name+".*.part")),"Temporary result removed "+name)
        sentinel=work/"existing.flac";sentinel.write_bytes(b"keep")
        code,reply=run(work/"part_01.mp4",sentinel)
        check(code!=0 and reply["code"]=="output_exists" and sentinel.read_bytes()==b"keep","Existing output preserved")
        code,reply=run("https://example.invalid/private",work/"network.flac")
        check(code!=0 and reply["code"]=="local_file_required","No network input")
    print(json.dumps({"checks":checks,"passed":True,"valid_outputs":records}))
if __name__=="__main__":
    main()
